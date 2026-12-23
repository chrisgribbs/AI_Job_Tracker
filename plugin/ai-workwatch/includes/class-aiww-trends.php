<?php
/**
 * Historical trend identification (methodology section 5, step 1).
 *
 * The site owner uploads historical occupation-level series as CSV
 * (ABS Labour Force occupation employment or hours, JSA Internet Vacancy
 * Index job ads) and, if the codes are OSCA, the ABS ANZSCO-to-OSCA
 * correspondence. The plugin then identifies trends in code:
 *
 *  1. Like months only: each occupation's series is reduced to one value a
 *     year, in the same calendar month as the latest observation, because
 *     monthly occupation data are not seasonally adjusted.
 *  2. Pre-2020 path: a straight line through the logs for 2014 to 2019.
 *  3. Deviation: the latest log value minus that line's projection, and the
 *     change since the same month of 2022. ChatGPT was released on 30
 *     November 2022, so for job ads (latest month November) the base is the
 *     month before release, and for quarterly ABS data (latest month
 *     February) it is February 2022, nine months before; labels say so.
 *  4. Exposure gradient: least squares of the deviation on standardised JSA
 *     automation exposure, weighted by 2021 employment, with robust (HC1)
 *     standard errors and a 95% interval; plus exposure fifths that each hold
 *     a fifth of 2021 employment. The same fifths (fifths()) define the
 *     overview lines, so the overview and the research page describe the
 *     same groups of occupations (method 2.5).
 *
 * This is descriptive, not the pre-registered causal test, and is labelled
 * so wherever it appears. No AI model touches these numbers; the model
 * comparison receives them to review.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class AIWW_Trends {

	const OPT       = 'aiww_trends';
	const CORR_OPT  = 'aiww_osca_corr';
	const SOURCE    = 'UPLOAD';
	const DATASETS  = array(
		'employment' => 'Employment by occupation (ABS Labour Force)',
		'hours'      => 'Hours worked by occupation (ABS Labour Force)',
		'ads'        => 'Online job ads by occupation (JSA Internet Vacancy Index)',
	);
	/** Short names used in sentences. */
	const NOUNS     = array(
		'employment' => 'employment',
		'hours'      => 'hours worked',
		'ads'        => 'online job ads',
	);
	const PRE_FROM  = 2014;
	const PRE_TO    = 2019;
	const BASE_YEAR = 2022;
	/** Bump when the stored result gains fields, so it is recomputed once. */
	const SCHEMA    = 5;
	/** ANZSCO (and OSCA) major groups, by the first digit of the code. */
	const MAJOR     = array(
		'1' => 'Managers',
		'2' => 'Professionals',
		'3' => 'Technicians and trades workers',
		'4' => 'Community and personal service workers',
		'5' => 'Clerical and administrative workers',
		'6' => 'Sales workers',
		'7' => 'Machinery operators and drivers',
		'8' => 'Labourers',
	);
	/**
	 * ANZSCO v1.3 sub-major groups, by the first two digits of a 4-digit
	 * code, in short words for the "Mostly" line, so a major
	 * group that appears in several bands says which part of it is there.
	 */
	const SUB_MAJOR = array(
		'11' => 'chief executives and general managers',
		'12' => 'farm managers',
		'13' => 'specialist managers',
		'14' => 'hospitality and retail managers',
		'21' => 'arts and media',
		'22' => 'business, HR and marketing',
		'23' => 'engineering, design and science',
		'24' => 'education',
		'25' => 'health',
		'26' => 'ICT',
		'27' => 'legal and social welfare',
		'31' => 'engineering, ICT and science technicians',
		'32' => 'automotive and engineering trades',
		'33' => 'construction trades',
		'34' => 'electrical and telecommunications trades',
		'35' => 'food trades',
		'36' => 'animal and horticultural workers',
		'39' => 'other trades',
		'41' => 'health and welfare support',
		'42' => 'carers and aides',
		'43' => 'hospitality workers',
		'44' => 'protective services',
		'45' => 'sports and personal services',
		'51' => 'office managers and program administrators',
		'52' => 'personal assistants and secretaries',
		'53' => 'general clerks',
		'54' => 'inquiry clerks and receptionists',
		'55' => 'numerical clerks',
		'56' => 'clerical and office support',
		'59' => 'other clerical workers',
		'61' => 'sales representatives and agents',
		'62' => 'sales assistants',
		'63' => 'sales support',
		'71' => 'machine and plant operators',
		'72' => 'mobile plant operators',
		'73' => 'road and rail drivers',
		'74' => 'storepersons',
		'81' => 'cleaners and laundry workers',
		'82' => 'construction and mining labourers',
		'83' => 'factory process workers',
		'84' => 'farm, forestry and garden workers',
		'85' => 'food preparation assistants',
		'89' => 'other labourers',
	);
	/** How many of the largest occupations to name in each band. */
	const EXAMPLES  = 6;

	/* ------------------------------ Upload ------------------------------ */

	/** "2022-11", "2022-11-01", "Nov-2022", "2022-Q4" or "2022Q4" to YYYY-MM. Quarters map to their ABS mid-quarter month. */
	public static function period( $s ) {
		$s = trim( (string) $s );
		if ( preg_match( '/^(\d{4})-(\d{2})(-\d{2})?$/', $s, $m ) ) {
			return $m[1] . '-' . $m[2];
		}
		if ( preg_match( '/^(\d{4})-?Q([1-4])$/i', $s, $m ) ) {
			return $m[1] . '-' . array( 1 => '02', 2 => '05', 3 => '08', 4 => '11' )[ (int) $m[2] ];
		}
		$t = strtotime( '1 ' . str_replace( '-', ' ', $s ) );
		return $t ? gmdate( 'Y-m', $t ) : '';
	}

	/**
	 * Parse a long-format CSV: a header row naming at least code, period and
	 * value (age optional). Returns rows or WP_Error. Pure.
	 */
	public static function parse( $csv ) {
		$lines = array_values( array_filter( preg_split( '/\r\n|\r|\n/', trim( (string) $csv ) ), 'strlen' ) );
		if ( count( $lines ) < 2 ) {
			return new WP_Error( 'aiww_upload', 'The file has no data rows.' );
		}
		$head = array_map( static function ( $h ) {
			return strtolower( trim( preg_replace( '/^\xEF\xBB\xBF/', '', $h ) ) );
		}, str_getcsv( array_shift( $lines ) ) );
		$col = array();
		foreach ( array( 'code', 'period', 'value', 'age' ) as $k ) {
			$i = array_search( $k, $head, true );
			if ( false !== $i ) {
				$col[ $k ] = $i;
			}
		}
		if ( ! isset( $col['code'], $col['period'], $col['value'] ) ) {
			return new WP_Error( 'aiww_upload', 'The header must include the columns code, period and value.' );
		}
		$out  = array();
		$skip = 0;
		foreach ( $lines as $line ) {
			$c    = str_getcsv( $line );
			$code = preg_replace( '/[^0-9A-Za-z]/', '', (string) ( $c[ $col['code'] ] ?? '' ) );
			$per  = self::period( $c[ $col['period'] ] ?? '' );
			$val  = str_replace( ',', '', (string) ( $c[ $col['value'] ] ?? '' ) );
			if ( '' === $code || '' === $per || ! is_numeric( $val ) ) {
				$skip++;
				continue;
			}
			$age   = isset( $col['age'] ) ? preg_replace( '/[^0-9A-Za-z+-]/', '', (string) ( $c[ $col['age'] ] ?? '' ) ) : '';
			$out[] = array( 'code' => $code, 'age' => $age, 'period' => $per, 'value' => (float) $val );
		}
		return array( 'rows' => $out, 'skipped' => $skip );
	}

	/** Store parsed rows, 500 to a query. Repeat uploads update in place. */
	public static function store( $dataset, array $rows, $filename ) {
		global $wpdb;
		$t   = AIWW_DB::t( 'observations' );
		$now = current_time( 'mysql', true );
		foreach ( array_chunk( $rows, 500 ) as $chunk ) {
			$vals = array();
			foreach ( $chunk as $r ) {
				$vals[] = $wpdb->prepare( '(%s, %s, %s, %s, %s, %f, %s, %s, %s)', self::SOURCE, $dataset, $r['code'] . ( $r['age'] ? '|' . $r['age'] : '' ), self::DATASETS[ $dataset ], $r['period'], $r['value'], '', 'upload:' . $filename, $now );
			}
			$wpdb->query( "INSERT INTO $t (source, dataflow, series_key, label, period, value, unit, source_url, imported_at) VALUES " . implode( ',', $vals )
				. ' ON DUPLICATE KEY UPDATE value = VALUES(value), source_url = VALUES(source_url), imported_at = VALUES(imported_at)' );
		}
		return count( $rows );
	}

	/* ------------------- Historical files in the repo ------------------- */

	const MANIFEST_OPT = 'aiww_history_manifest';
	const HASHES_OPT   = 'aiww_history_hashes';
	const SNOOZE_OPT   = 'aiww_history_snooze';

	/**
	 * Called from the feed sync: loads data/history/manifest.json and imports
	 * any listed CSV whose contents changed since the last import.
	 */
	public static function sync_history( array $report ) {
		$m = AIWW_Feed::fetch_json( 'data/history/manifest.json' );
		if ( is_wp_error( $m ) ) {
			$report['errors'][] = $m->get_error_message();
			return $report;
		}
		if ( ! is_array( $m ) ) {
			return $report;
		}
		update_option( self::MANIFEST_OPT, $m, false );
		$hashes  = (array) get_option( self::HASHES_OPT, array() );
		$changed = false;
		foreach ( (array) ( $m['datasets'] ?? array() ) as $d ) {
			$ds   = (string) ( $d['dataset'] ?? '' );
			$file = (string) ( $d['file'] ?? '' );
			if ( ! isset( self::DATASETS[ $ds ] ) || '' === $file ) {
				continue;
			}
			$csv = AIWW_Feed::fetch_raw( $file );
			if ( is_wp_error( $csv ) ) {
				$report['errors'][] = $csv->get_error_message();
				continue;
			}
			if ( null === $csv || ( $hashes[ $file ] ?? '' ) === md5( $csv ) ) {
				continue;
			}
			$p = self::parse( $csv );
			if ( is_wp_error( $p ) ) {
				$report['errors'][] = $file . ': ' . $p->get_error_message();
				continue;
			}
			self::store( $ds, $p['rows'], basename( $file ) );
			$hashes[ $file ] = md5( $csv );
			$changed         = true;
			$report['history'][ $ds ] = count( $p['rows'] );
		}
		update_option( self::HASHES_OPT, $hashes, false );
		if ( $changed ) {
			self::compute();
		}
		return $report;
	}

	/**
	 * What each dataset needs: missing, due for an update, current, or final
	 * (no further releases). Pure given the latest periods and today.
	 */
	public static function status( array $manifest, array $latest, $today ) {
		$out  = array();
		$list = array();
		foreach ( (array) ( $manifest['datasets'] ?? array() ) as $d ) {
			$list[ $d['dataset'] ] = $d;
		}
		foreach ( (array) ( $manifest['expected'] ?? array() ) as $d ) {
			$list[ $d['dataset'] ] = ( $list[ $d['dataset'] ] ?? array() ) + $d;
		}
		foreach ( $list as $ds => $d ) {
			$last = $latest[ $ds ] ?? '';
			$freq = $d['frequency'] ?? 'monthly';
			$lag  = 'quarterly' === $freq ? 7 : 3; // Months after which a newer release should exist.
			if ( '' === $last ) {
				$state = 'missing';
			} elseif ( 'final' === ( $d['status'] ?? '' ) ) {
				$state = 'final';
			} else {
				list( $y, $mo ) = array_map( 'intval', explode( '-', $last ) );
				list( $ty, $tm ) = array_map( 'intval', explode( '-', substr( $today, 0, 7 ) ) );
				$state = ( $ty * 12 + $tm ) - ( $y * 12 + $mo ) > $lag ? 'due' : 'current';
			}
			$out[ $ds ] = array(
				'dataset'    => $ds,
				'title'      => $d['title'] ?? ( self::DATASETS[ $ds ] ?? $ds ),
				'state'      => $state,
				'last'       => $last,
				'source_url' => $d['source_url'] ?? '',
				'file_hint'  => $d['file_hint'] ?? ( $d['source_file'] ?? '' ),
				'note'       => $d['status_note'] ?? '',
			);
		}
		return $out;
	}

	/** Latest period held for each dataset. */
	public static function latest_periods() {
		global $wpdb;
		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT dataflow, MAX(period) p FROM ' . AIWW_DB::t( 'observations' ) . ' WHERE source = %s GROUP BY dataflow', self::SOURCE ), ARRAY_A );
		$out  = array();
		foreach ( (array) $rows as $r ) {
			$out[ $r['dataflow'] ] = $r['p'];
		}
		return $out;
	}

	public static function current_status() {
		return self::status( (array) get_option( self::MANIFEST_OPT, array() ), self::latest_periods(), wp_date( 'Y-m-d' ) );
	}

	/** Admin prompt when a dataset is missing or due, with where to get it and an upload button. */
	public static function admin_notice() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		$snooze = (array) get_option( self::SNOOZE_OPT, array() );
		$need   = array_filter( self::current_status(), static function ( $d ) use ( $snooze ) {
			return in_array( $d['state'], array( 'missing', 'due' ), true ) && ( $snooze[ $d['dataset'] . '|' . $d['last'] ] ?? 0 ) < time();
		} );
		if ( ! $need ) {
			return;
		}
		$upload = admin_url( 'admin.php?page=aiww&tab=data#aiww-history' );
		echo '<div class="notice notice-warning"><p><strong>AI WorkWatch: historical data needs updating.</strong></p><ul style="list-style:disc;margin-left:20px">';
		foreach ( $need as $d ) {
			echo '<li>' . esc_html( $d['title'] ) . ': ' . esc_html( 'missing' === $d['state'] ? 'not loaded yet.' : 'latest period held is ' . $d['last'] . '; a newer release should be out.' ) . ' '
				. ( $d['source_url'] ? '<a href="' . esc_url( $d['source_url'] ) . '" target="_blank" rel="noopener">Get the latest file</a>' . ( $d['file_hint'] ? ' (<code>' . esc_html( $d['file_hint'] ) . '</code>)' : '' ) . ', then ' : '' )
				. '<a class="button button-small" href="' . esc_url( $upload ) . '">Upload it</a> '
				. '<a href="' . esc_url( wp_nonce_url( admin_url( 'admin-post.php?action=aiww_history_snooze&key=' . rawurlencode( $d['dataset'] . '|' . $d['last'] ) ), 'aiww_history_snooze' ) ) . '">Remind me in 2 weeks</a></li>';
		}
		echo '</ul></div>';
	}

	public static function do_snooze() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( 'Not allowed.' );
		}
		check_admin_referer( 'aiww_history_snooze' );
		$s = (array) get_option( self::SNOOZE_OPT, array() );
		$s[ sanitize_text_field( wp_unslash( $_GET['key'] ?? '' ) ) ] = time() + 14 * DAY_IN_SECONDS;
		update_option( self::SNOOZE_OPT, $s, false );
		wp_safe_redirect( wp_get_referer() ? wp_get_referer() : admin_url( 'admin.php?page=aiww' ) );
		exit;
	}

	/**
	 * Read JSA's own Internet Vacancy Index workbook (the ANZSCO 4-digit
	 * "states and territories" file) unchanged: a sheet whose header row is
	 * ANZSCO_CODE, ANZSCO_TITLE, state, then one column per month. Only the
	 * national (AUST) rows are kept. Streams the sheet, so large files fit
	 * in memory. Returns rows like parse() or WP_Error.
	 */
	public static function parse_ivi_xlsx( $file ) {
		if ( ! class_exists( 'ZipArchive' ) || ! class_exists( 'XMLReader' ) ) {
			return new WP_Error( 'aiww_upload', 'This server cannot read Excel files (ZipArchive or XMLReader missing). Save the sheet as CSV instead.' );
		}
		$zip = new ZipArchive();
		if ( true !== $zip->open( $file ) ) {
			return new WP_Error( 'aiww_upload', 'The file is not a readable Excel workbook.' );
		}
		$strings = array();
		$ss      = $zip->getFromName( 'xl/sharedStrings.xml' );
		if ( $ss ) {
			$x = new XMLReader();
			$x->XML( $ss );
			while ( $x->read() ) {
				if ( XMLReader::ELEMENT === $x->nodeType && 'si' === $x->localName ) {
					$strings[] = trim( (string) $x->readString() );
				}
			}
		}
		$sheets = array();
		for ( $i = 0; $i < $zip->numFiles; $i++ ) {
			$n = $zip->getNameIndex( $i );
			if ( preg_match( '#^xl/worksheets/sheet\d+\.xml$#', $n ) ) {
				$sheets[] = $n;
			}
		}
		$zip->close();
		natsort( $sheets );
		$col = static function ( $ref ) {
			$letters = preg_replace( '/\d/', '', $ref );
			$n       = 0;
			foreach ( str_split( $letters ) as $ch ) {
				$n = $n * 26 + ( ord( $ch ) - 64 );
			}
			return $n - 1;
		};
		foreach ( $sheets as $sheet ) {
			$x = new XMLReader();
			if ( ! $x->open( 'zip://' . $file . '#' . $sheet ) ) {
				continue;
			}
			$head = null;
			$rows = array();
			$skip = 0;
			while ( $x->read() ) {
				if ( XMLReader::ELEMENT !== $x->nodeType || 'row' !== $x->localName ) {
					continue;
				}
				$row = simplexml_load_string( $x->readOuterXml() );
				$c   = array();
				foreach ( $row->c as $cell ) {
					$v = isset( $cell->v ) ? (string) $cell->v : '';
					if ( 's' === (string) $cell['t'] ) {
						$v = $strings[ (int) $v ] ?? '';
					} elseif ( 'inlineStr' === (string) $cell['t'] ) {
						$v = (string) $cell->is->t;
					}
					$c[ $col( (string) $cell['r'] ) ] = $v;
				}
				if ( null === $head ) {
					if ( 'ANZSCO_CODE' !== strtoupper( trim( $c[0] ?? '' ) ) ) {
						break; // Not the data sheet.
					}
					$head = array();
					foreach ( $c as $i => $v ) {
						if ( $i >= 3 && is_numeric( $v ) ) {
							$head[ $i ] = gmdate( 'Y-m', (int) round( ( (float) $v - 25569 ) * 86400 ) ); // Excel serial date.
						}
					}
					continue;
				}
				$code = trim( $c[0] ?? '' );
				if ( 'AUST' !== strtoupper( trim( $c[2] ?? '' ) ) || ! preg_match( '/^\d{4}$/', $code ) ) {
					continue;
				}
				foreach ( $head as $i => $per ) {
					if ( isset( $c[ $i ] ) && is_numeric( $c[ $i ] ) ) {
						$rows[] = array( 'code' => $code, 'age' => '', 'period' => $per, 'value' => round( (float) $c[ $i ], 2 ) );
					} else {
						$skip++;
					}
				}
			}
			$x->close();
			if ( $head ) {
				return $rows ? array( 'rows' => $rows, 'skipped' => $skip ) : new WP_Error( 'aiww_upload', 'No national (AUST) occupation rows found.' );
			}
		}
		return new WP_Error( 'aiww_upload', 'No sheet with an ANZSCO_CODE header was found. Use the JSA "ANZSCO 4-digit occupations, states and territories" file.' );
	}

	/** ANZSCO-to-OSCA correspondence CSV: columns osca and anzsco. Returns osca => [anzsco, ...]. Pure. */
	public static function parse_corr( $csv ) {
		$lines = array_values( array_filter( preg_split( '/\r\n|\r|\n/', trim( (string) $csv ) ), 'strlen' ) );
		$head  = array_map( 'strtolower', array_map( 'trim', str_getcsv( (string) array_shift( $lines ) ) ) );
		$o     = array_search( 'osca', $head, true );
		$a     = array_search( 'anzsco', $head, true );
		if ( false === $o || false === $a ) {
			return new WP_Error( 'aiww_upload', 'The correspondence needs the columns osca and anzsco.' );
		}
		$map = array();
		foreach ( $lines as $line ) {
			$c  = str_getcsv( $line );
			$os = preg_replace( '/\D/', '', (string) ( $c[ $o ] ?? '' ) );
			$an = substr( preg_replace( '/\D/', '', (string) ( $c[ $a ] ?? '' ) ), 0, 4 );
			if ( '' !== $os && 4 === strlen( $an ) ) {
				$map[ $os ][] = $an;
			}
		}
		foreach ( $map as $k => $v ) {
			$map[ $k ] = array_values( array_unique( $v ) );
		}
		return $map;
	}

	/* ----------------------------- Statistics --------------------------- */

	/** Slope and intercept of y on x by least squares. Pure. */
	public static function line( array $x, array $y ) {
		$n = count( $x );
		if ( $n < 2 ) {
			return null;
		}
		$mx = array_sum( $x ) / $n;
		$my = array_sum( $y ) / $n;
		$sxx = 0.0;
		$sxy = 0.0;
		foreach ( $x as $i => $xi ) {
			$sxx += ( $xi - $mx ) ** 2;
			$sxy += ( $xi - $mx ) * ( $y[ $i ] - $my );
		}
		if ( $sxx <= 0 ) {
			return null;
		}
		$b = $sxy / $sxx;
		return array( $my - $b * $mx, $b );
	}

	/**
	 * Weighted least squares of y on one regressor with HC1 robust standard
	 * errors. Returns slope, its standard error and the 95% interval. Pure.
	 */
	public static function wls( array $x, array $y, array $w ) {
		$n  = count( $x );
		$sw = array_sum( $w );
		if ( $n < 3 || $sw <= 0 ) {
			return null;
		}
		$mx = 0.0;
		$my = 0.0;
		foreach ( $x as $i => $xi ) {
			$mx += $w[ $i ] * $xi;
			$my += $w[ $i ] * $y[ $i ];
		}
		$mx /= $sw;
		$my /= $sw;
		$sxx = 0.0;
		$sxy = 0.0;
		foreach ( $x as $i => $xi ) {
			$sxx += $w[ $i ] * ( $xi - $mx ) ** 2;
			$sxy += $w[ $i ] * ( $xi - $mx ) * ( $y[ $i ] - $my );
		}
		if ( $sxx <= 0 ) {
			return null;
		}
		$b    = $sxy / $sxx;
		$a    = $my - $b * $mx;
		$meat = 0.0;
		foreach ( $x as $i => $xi ) {
			$e     = $y[ $i ] - $a - $b * $xi;
			$meat += ( $w[ $i ] * ( $xi - $mx ) * $e ) ** 2;
		}
		$se = sqrt( $meat / ( $sxx ** 2 ) * $n / ( $n - 2 ) );
		return array( 'slope' => $b, 'se' => $se, 'lo95' => $b - 1.96 * $se, 'hi95' => $b + 1.96 * $se, 'n' => $n );
	}

	/** Exposure score (0 to 1) by 4-digit ANZSCO code, from the JSA data. */
	public static function exposure( $occ = null ) {
		$occ = null === $occ ? get_option( 'aiww_occupations' ) : $occ;
		$out = array();
		foreach ( (array) ( $occ['occupations'] ?? array() ) as $o ) {
			if ( preg_match( '/^([0-9.]+)/', (string) ( $o['automation_exposure'] ?? '' ), $m ) ) {
				$out[ (string) $o['code'] ] = (float) $m[1];
			}
		}
		return $out;
	}

	/**
	 * Identify trends in one dataset. $series is code => [ 'YYYY-MM' => value ].
	 * Pure, so it can be unit tested; compute() feeds it from the database.
	 */
	public static function analyse( array $series, array $exposure, array $corr = array(), array $weights = array() ) {
		$latest = '';
		foreach ( $series as $s ) {
			$latest = max( $latest, (string) max( array_keys( $s ) ) );
		}
		if ( '' === $latest ) {
			return null;
		}
		list( $ly, $lm ) = array_map( 'intval', explode( '-', $latest ) );
		$month = sprintf( '%02d', $lm );
		$occ   = array();
		$skip  = array( 'no_exposure' => 0, 'short_history' => 0, 'split_or_merged' => 0 );
		foreach ( $series as $code => $s ) {
			$code = (string) $code;
			if ( isset( $exposure[ $code ] ) ) {
				$e = $exposure[ $code ];
			} elseif ( isset( $corr[ $code ] ) ) {
				$vals = array_values( array_intersect_key( $exposure, array_flip( $corr[ $code ] ) ) );
				if ( ! $vals ) {
					$skip['no_exposure']++;
					continue;
				}
				if ( count( $corr[ $code ] ) > 1 ) {
					$skip['split_or_merged']++; // Kept, scored by the mean of its ANZSCO parts, and flagged.
				}
				$e = array_sum( $vals ) / count( $vals );
			} else {
				$skip['no_exposure']++;
				continue;
			}
			$px = array();
			$py = array();
			for ( $yr = self::PRE_FROM; $yr <= self::PRE_TO; $yr++ ) {
				$v = $s[ "$yr-$month" ] ?? null;
				if ( $v > 0 ) {
					$px[] = $yr;
					$py[] = log( $v );
				}
			}
			$base = $s[ self::BASE_YEAR . "-$month" ] ?? null;
			$now  = $s[ $latest ] ?? null;
			$fit  = count( $px ) >= 4 ? self::line( $px, $py ) : null;
			if ( ! $fit || ! ( $base > 0 ) || ! ( $now > 0 ) || $ly <= self::BASE_YEAR ) {
				$skip['short_history']++;
				continue;
			}
			$occ[] = array(
				'code'      => $code,
				'exposure'  => $e,
				'size'      => self::size( $weights, $code, $base ),
				'deviation' => log( $now ) - ( $fit[0] + $fit[1] * $ly ),
				'change'    => log( $now ) - log( $base ),
			);
		}
		if ( count( $occ ) < 10 ) {
			return array( 'latest' => $latest, 'occupations' => count( $occ ), 'skipped' => $skip, 'gradient' => null, 'quintiles' => array() );
		}
		$ex  = wp_list_pluck( $occ, 'exposure' );
		$mu  = array_sum( $ex ) / count( $ex );
		$sd  = sqrt( array_sum( array_map( static function ( $v ) use ( $mu ) {
			return ( $v - $mu ) ** 2;
		}, $ex ) ) / max( 1, count( $ex ) - 1 ) );
		$z   = array_map( static function ( $v ) use ( $mu, $sd ) {
			return $sd > 0 ? ( $v - $mu ) / $sd : 0;
		}, $ex );
		$w   = wp_list_pluck( $occ, 'size' );
		$out = array(
			'latest'      => $latest,
			'base'        => self::BASE_YEAR . "-$month",
			'month_name'  => gmdate( 'F', gmmktime( 0, 0, 0, (int) $month, 1, 2000 ) ),
			'weights'     => $weights ? '2021_employment' : 'base_size',
			'occupations' => count( $occ ),
			'skipped'     => $skip,
			'gradient'    => array(
				'deviation_weighted'   => self::wls( $z, wp_list_pluck( $occ, 'deviation' ), $w ),
				'deviation_unweighted' => self::wls( $z, wp_list_pluck( $occ, 'deviation' ), array_fill( 0, count( $z ), 1 ) ),
				'change_weighted'      => self::wls( $z, wp_list_pluck( $occ, 'change' ), $w ),
			),
			'quintiles'   => self::quintiles( $occ ),
		);
		return $out;
	}

	/** An occupation's weight: its 2021 employment when known, else its size in the base month. */
	private static function size( array $weights, $code, $base ) {
		return isset( $weights[ $code ] ) && $weights[ $code ] > 0 ? (float) $weights[ $code ] : (float) $base;
	}

	/**
	 * The one definition of the exposure fifths, used by the research table and
	 * the overview lines alike: occupations ranked by exposure (ties by code),
	 * each placed by the midpoint of its weight in the running total, so every
	 * fifth holds about a fifth of the total weight. $occ rows need code,
	 * exposure and size. Returns code => fifth (1 least to 5 most exposed). Pure.
	 */
	public static function fifths( array $occ ) {
		usort( $occ, static function ( $a, $b ) {
			return $a['exposure'] <=> $b['exposure'] ?: strcmp( (string) $a['code'], (string) $b['code'] );
		} );
		$total = array_sum( wp_list_pluck( $occ, 'size' ) );
		$cum   = 0.0;
		$out   = array();
		foreach ( $occ as $o ) {
			$mid  = $total > 0 ? ( $cum + $o['size'] / 2 ) / $total : 0;
			$cum += $o['size'];
			$out[ (string) $o['code'] ] = min( 5, 1 + (int) floor( $mid * 5 ) );
		}
		return $out;
	}

	/**
	 * 2021 employment by code (mean of the 2021 observations), the weights the
	 * fixed test plan uses (PREREGISTRATION.md section 2). Pure.
	 */
	public static function weights_2021( array $employment ) {
		$w = array();
		foreach ( $employment as $code => $s ) {
			$v = array();
			foreach ( $s as $p => $x ) {
				if ( 0 === strpos( (string) $p, '2021-' ) && $x > 0 ) {
					$v[] = (float) $x;
				}
			}
			if ( $v ) {
				$w[ (string) $code ] = array_sum( $v ) / count( $v );
			}
		}
		return $w;
	}

	/**
	 * Size-weighted exposure quintiles with weighted mean deviation and change,
	 * plus who is in each band: the largest occupations by code and each
	 * major group's share of the band's size. Pure.
	 */
	public static function quintiles( array $occ ) {
		$band = self::fifths( $occ );
		$q    = array();
		foreach ( $occ as $o ) {
			$q[ $band[ (string) $o['code'] ] ][] = $o;
		}
		ksort( $q );
		$out = array();
		foreach ( $q as $k => $list ) {
			$s = array_sum( wp_list_pluck( $list, 'size' ) );
			$d = 0.0;
			$c = 0.0;
			foreach ( $list as $o ) {
				$d += $o['size'] * $o['deviation'];
				$c += $o['size'] * $o['change'];
			}
			$ex       = wp_list_pluck( $list, 'exposure' );
			$big      = $list;
			usort( $big, static function ( $a, $b ) {
				return $b['size'] <=> $a['size'];
			} );
			$groups = array();
			$subs   = array();
			foreach ( $list as $o ) {
				$g            = substr( (string) $o['code'], 0, 1 );
				$groups[ $g ] = ( $groups[ $g ] ?? 0 ) + $o['size'] / $s;
				if ( 4 === strlen( (string) $o['code'] ) ) { // ANZSCO unit groups; OSCA sub-majors differ.
					$sg          = substr( (string) $o['code'], 0, 2 );
					$subs[ $sg ] = ( $subs[ $sg ] ?? 0 ) + $o['size'] / $s;
				}
			}
			arsort( $groups );
			arsort( $subs );
			$out[ $k ] = array(
				'quintile'     => $k,
				'occupations'  => count( $list ),
				'exposure_min' => min( $ex ),
				'exposure_max' => max( $ex ),
				'deviation'    => $d / $s,
				'change'       => $c / $s,
				'examples'     => array_map( 'strval', wp_list_pluck( array_slice( $big, 0, self::EXAMPLES ), 'code' ) ),
				'groups'       => $groups,
				'subgroups'    => $subs,
			);
		}
		ksort( $out );
		return array_values( $out );
	}

	/**
	 * Lines for the overview: the summed series of the most exposed fifth of
	 * occupations against the least exposed fifth, each indexed to 100 in the
	 * same month of BASE_YEAR, from 2019 on. Only occupations with a value in
	 * every period shown are summed, so the lines never jump when one drops
	 * out. Also each occupation's change since the base month. Pure.
	 */
	public static function lines( array $series, array $exposure, array $corr = array(), array $weights = array() ) {
		$latest = '';
		foreach ( $series as $s ) {
			$latest = max( $latest, (string) max( array_keys( $s ) ) );
		}
		if ( '' === $latest ) {
			return null;
		}
		$base = self::BASE_YEAR . substr( $latest, 4 );
		$from = '2019-01';
		$per  = array();
		foreach ( $series as $s ) {
			foreach ( $s as $p => $v ) {
				if ( $p >= $from ) {
					$per[ $p ] = true;
				}
			}
		}
		ksort( $per );
		$per    = array_keys( $per );
		$rows   = array();
		$change = array();
		foreach ( $series as $code => $s ) {
			$code = (string) $code;
			if ( isset( $exposure[ $code ] ) ) {
				$e = $exposure[ $code ];
			} elseif ( isset( $corr[ $code ] ) && ( $vals = array_values( array_intersect_key( $exposure, array_flip( $corr[ $code ] ) ) ) ) ) {
				$e = array_sum( $vals ) / count( $vals );
			} else {
				continue;
			}
			if ( ( $s[ $base ] ?? 0 ) > 0 && isset( $s[ $latest ] ) ) {
				$change[ $code ] = $s[ $latest ] / $s[ $base ] - 1;
			}
			foreach ( $per as $p ) {
				if ( ! isset( $s[ $p ] ) ) {
					continue 2;
				}
			}
			$rows[] = array( 'code' => $code, 'e' => $e, 's' => $s, 'exposure' => $e, 'size' => self::size( $weights, $code, $s[ $base ] ?? 0 ) );
		}
		if ( count( $rows ) < 10 || ! in_array( $base, $per, true ) ) {
			return null;
		}
		usort( $rows, static function ( $a, $b ) {
			return $a['e'] <=> $b['e'] ?: strcmp( $a['code'], $b['code'] );
		} );
		$band  = self::fifths( $rows );
		$pick  = static function ( $k ) use ( $rows, $band ) {
			return array_values( array_filter( $rows, static function ( $r ) use ( $k, $band ) {
				return $k === $band[ $r['code'] ];
			} ) );
		};
		$out = array( 'base' => $base, 'latest' => $latest, 'periods' => $per, 'change' => $change, 'occupations' => count( $rows ), 'weights' => $weights ? '2021_employment' : 'base_size' );
		foreach ( array( 'least' => $pick( 1 ), 'most' => $pick( 5 ) ) as $g => $list ) {
			if ( ! $list ) {
				return null;
			}
			$sum = array();
			foreach ( $per as $p ) {
				$sum[ $p ] = array_sum( array_map( static function ( $r ) use ( $p ) {
					return $r['s'][ $p ];
				}, $list ) );
			}
			$b           = $sum[ $base ];
			$out[ $g ]   = array(
				'occupations'  => count( $list ),
				'exposure_min' => $list[0]['e'],
				'exposure_max' => end( $list )['e'],
				'index'        => array_map( static function ( $v ) use ( $b ) {
					return $b > 0 ? round( 100 * $v / $b, 2 ) : null;
				}, array_values( $sum ) ),
			);
		}
		return $out;
	}

	/** Run the analysis on every uploaded dataset (all ages) and store it. */
	public static function compute() {
		global $wpdb;
		$exp  = self::exposure();
		$corr = (array) get_option( self::CORR_OPT, array() );
		$res  = array( 'time' => current_time( 'mysql', true ), 'schema' => self::SCHEMA, 'datasets' => array() );
		$all  = array();
		foreach ( array_keys( self::DATASETS ) as $ds ) {
			$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT series_key, period, value FROM ' . AIWW_DB::t( 'observations' ) . ' WHERE source = %s AND dataflow = %s', self::SOURCE, $ds ), ARRAY_A );
			$s    = array();
			foreach ( (array) $rows as $r ) {
				if ( false === strpos( $r['series_key'], '|' ) ) { // All ages only here; age splits are kept for the full model.
					$s[ $r['series_key'] ][ $r['period'] ] = (float) $r['value'];
				}
			}
			if ( $s ) {
				$all[ $ds ] = $s;
			}
		}
		$w = isset( $all['employment'] ) ? self::weights_2021( $all['employment'] ) : array();
		foreach ( $all as $ds => $s ) {
			$res['datasets'][ $ds ] = self::analyse( $s, $exp, $corr, $w );
			$res['lines'][ $ds ]    = self::lines( $s, $exp, $corr, $w );
		}
		AIWW_Feed::save( self::OPT, $res );
		return $res;
	}

	public static function results() {
		$r = get_option( self::OPT );
		if ( is_array( $r ) && ! empty( $r['datasets'] ) && (int) ( $r['schema'] ?? 1 ) < self::SCHEMA ) {
			$r = self::compute(); // Stored before bands listed their occupations (2) or the overview lines (3).
		}
		return is_array( $r ) ? $r : array( 'datasets' => array() );
	}

	/** Overview lines by dataset; results() recomputes once if they were stored before lines existed. */
	public static function overview_lines() {
		return array_filter( (array) ( self::results()['lines'] ?? array() ) );
	}

	/** Occupation names by code, from the JSA exposure data. */
	private static function names() {
		$occ = get_option( 'aiww_occupations' );
		$out = array();
		foreach ( (array) ( $occ['occupations'] ?? array() ) as $o ) {
			if ( ! empty( $o['code'] ) && ! empty( $o['name'] ) ) {
				$out[ (string) $o['code'] ] = (string) $o['name'];
			}
		}
		return $out;
	}

	/** Plain words for each band, so a reader in any field can place their own job. */
	private static function band_label( $k ) {
		$l = array(
			1 => __( 'Least exposed', 'ai-workwatch' ),
			2 => __( 'Less exposed', 'ai-workwatch' ),
			3 => __( 'Middle', 'ai-workwatch' ),
			4 => __( 'More exposed', 'ai-workwatch' ),
			5 => __( 'Most exposed', 'ai-workwatch' ),
		);
		return $l[ (int) $k ] ?? '';
	}

	/**
	 * " (mainly health 19%)": up to two of the largest sub-major groups of
	 * one major group in a band, each at least 4% of the band, so a group
	 * such as Professionals that appears in several bands says which
	 * professionals. Escaped HTML; empty when there is nothing to add.
	 */
	private static function sub_mix( array $subs, $major ) {
		$parts = array();
		foreach ( $subs as $sg => $share ) {
			$sg = (string) $sg;
			if ( 0 === strpos( $sg, $major ) && isset( self::SUB_MAJOR[ $sg ] ) && $share >= 0.04 && count( $parts ) < 2 ) {
				$parts[] = self::SUB_MAJOR[ $sg ] . ' ' . round( 100 * $share ) . '%';
			}
		}
		return $parts ? ' <span class="aiww-band-sub">(' . esc_html( sprintf( __( 'mainly %s', 'ai-workwatch' ), implode( '; ', $parts ) ) ) . ')</span>' : '';
	}

	/** "Who is in each band": main occupation groups and the largest occupations, from the data. */
	private static function bands( array $quintiles, $noun, $base, $open ) {
		if ( empty( $quintiles[0]['examples'] ) ) {
			return '';
		}
		$names = self::names();
		$h     = '<details class="aiww-bands"' . ( $open ? ' open' : '' ) . '><summary>' . esc_html__( 'Who is in each band', 'ai-workwatch' ) . '</summary>'
			. '<p class="aiww-note">' . esc_html( ( __( 'Every occupation is ranked by its JSA automation exposure score, lowest to highest, then cut into five bands that each hold a fifth of 2021 employment, so a band can hold many small occupations or a few large ones. Bands are relative: band 5 is the most exposed fifth of the workforce, which is not the same as JSA’s “high” label (0.7 and above). “Mostly” names the ANZSCO major groups that make up most of a band; the brackets say which parts of each group they are, because a broad group such as Professionals spans every band (health professionals sit low, ICT and accounting professionals high). To place your own job, find its score in Occupations and match it to the score ranges below.', 'ai-workwatch' ) ) ) . '</p><dl>';
		foreach ( $quintiles as $q ) {
			$k     = (int) $q['quintile'];
			$mix   = array();
			foreach ( array_slice( (array) ( $q['groups'] ?? array() ), 0, 3, true ) as $g => $share ) {
				if ( isset( self::MAJOR[ (string) $g ] ) && $share >= 0.1 ) {
					$mix[] = esc_html( self::MAJOR[ (string) $g ] . ' ' . round( 100 * $share ) . '%' ) . self::sub_mix( (array) ( $q['subgroups'] ?? array() ), (string) $g );
				}
			}
			$jobs = array();
			foreach ( (array) $q['examples'] as $code ) {
				if ( isset( $names[ $code ] ) ) {
					$jobs[] = $names[ $code ];
				}
			}
			$h .= '<dt><span class="aiww-band-n">' . $k . '</span> ' . esc_html( self::band_label( $k ) )
				. ' <span class="aiww-band-range">' . esc_html( sprintf( __( 'score %s', 'ai-workwatch' ), number_format( $q['exposure_min'], 2 ) . '–' . number_format( $q['exposure_max'], 2 ) ) ) . '</span></dt><dd>';
			if ( $mix ) {
				$h .= '<span class="aiww-band-mix"><strong>' . esc_html__( 'Mostly:', 'ai-workwatch' ) . '</strong> ' . implode( '; ', $mix ) . '</span>';
			}
			if ( $jobs ) {
				$h .= '<span class="aiww-band-jobs"><strong>' . esc_html__( 'Largest occupations:', 'ai-workwatch' ) . '</strong> ' . esc_html( implode( '; ', $jobs ) ) . '</span>';
			}
			$h .= '</dd>';
		}
		return $h . '</dl></details>';
	}

	/* ------------------------------ Public ------------------------------ */

	/** "2026-11" as "Nov 2026". */
	private static function month( $p ) {
		return preg_match( '/^(\d{4})-(\d{2})$/', (string) $p, $m ) ? gmdate( 'M', gmmktime( 0, 0, 0, (int) $m[2], 1, 2000 ) ) . ' ' . $m[1] : (string) $p;
	}

	/**
	 * Where the base month sits against ChatGPT's release (30 November 2022),
	 * in words that finish "so this period ...". Pure.
	 */
	public static function base_note( $base ) {
		if ( $base >= '2022-12' ) {
			return __( 'starts after it', 'ai-workwatch' );
		}
		$months = ( 2022 - (int) substr( $base, 0, 4 ) ) * 12 + 11 - (int) substr( $base, 5, 2 );
		return 0 === $months
			? __( 'starts in the month of the release, mostly before it', 'ai-workwatch' )
			: sprintf( _n( 'starts %d month before it', 'starts %d months before it', $months, 'ai-workwatch' ), $months );
	}

	private static function pc( $logdiff ) {
		return sprintf( '%+.1f%%', 100 * ( exp( $logdiff ) - 1 ) );
	}

	public static function render() {
		$r = self::results();
		$h = '<section class="aiww-trends"><h3>' . esc_html__( 'Trends in the historical data', 'ai-workwatch' ) . '</h3>'
			. '<p>' . esc_html__( 'These tables sort jobs into five equal groups, from least to most open to AI, and show how each group has moved. If AI were replacing work, the most exposed groups should be doing worse. The figures come from official data. They are descriptive, not proof of cause.', 'ai-workwatch' ) . '</p>';
		if ( empty( $r['datasets'] ) ) {
			return $h . '<p class="aiww-empty">' . esc_html__( 'Historical occupation data has not been loaded yet.', 'ai-workwatch' ) . '</p></section>';
		}
		$first = true;
		foreach ( $r['datasets'] as $ds => $a ) {
			$h .= '<h4>' . esc_html( self::DATASETS[ $ds ] ?? $ds ) . '</h4>';
			if ( empty( $a['gradient'] ) ) {
				$h .= '<p class="aiww-empty">' . esc_html( sprintf( __( 'Too few occupations with full history (%d) to estimate a trend.', 'ai-workwatch' ), (int) ( $a['occupations'] ?? 0 ) ) ) . '</p>';
				continue;
			}
			$g  = $a['gradient']['deviation_weighted'];
			$from = self::month( $a['base'] );
			$to   = self::month( $a['latest'] );
			$lo   = reset( $a['quintiles'] );
			$hi   = end( $a['quintiles'] );
			if ( $lo && $hi ) {
				/* translators: 1: base month, 2: latest month, 3: change in the most exposed band, 4: in the least exposed band */
				$h .= '<p>' . esc_html( sprintf( __( 'From %1$s to %2$s, the average change was %3$s in the most exposed jobs and %4$s in the least exposed.', 'ai-workwatch' ), $from, $to, self::pc( $hi['change'] ), self::pc( $lo['change'] ) ) ) . '</p>';
			}
			$h .= '<table class="aiww-table"><thead><tr><th>' . esc_html__( 'Exposure band', 'ai-workwatch' ) . '</th><th>' . esc_html__( 'AI exposure score', 'ai-workwatch' ) . '</th><th>' . esc_html__( 'Occupations', 'ai-workwatch' ) . '</th><th>' . esc_html( sprintf( __( 'Change, %1$s to %2$s', 'ai-workwatch' ), $from, $to ) ) . '</th><th>' . esc_html__( 'Compared with the 2014 to 2019 trend', 'ai-workwatch' ) . '</th></tr></thead><tbody>';
			foreach ( $a['quintiles'] as $q ) {
				$h .= '<tr><td>' . (int) $q['quintile'] . ' ' . esc_html( self::band_label( $q['quintile'] ) ) . '</td><td>' . esc_html( number_format( $q['exposure_min'], 2 ) . '–' . number_format( $q['exposure_max'], 2 ) ) . '</td><td>' . (int) $q['occupations'] . '</td><td>' . esc_html( self::pc( $q['change'] ) ) . '</td><td>' . esc_html( self::pc( $q['deviation'] ) ) . '</td></tr>';
			}
			$h .= '</tbody></table><details class="aiww-figs aiww-tech"><summary>' . esc_html__( 'How to read the table, and the figures for research readers', 'ai-workwatch' ) . '</summary><p>' . esc_html( sprintf(
				__( 'For each step up in AI automation exposure (one standard deviation), %1$s in %2$s stood %3$s against its 2014 to 2019 path (95%% range %4$s to %5$s), across %6$d occupations.', 'ai-workwatch' ),
				self::NOUNS[ $ds ] ?? $ds, self::month( $a['latest'] ), self::pc( $g['slope'] ), self::pc( $g['lo95'] ), self::pc( $g['hi95'] ), $a['occupations']
			) ) . '</p><p>' . esc_html( sprintf( __( 'The change column is the average change in each band from %1$s to the latest %2$s, the same month each year because the data are not seasonally adjusted. ChatGPT was released on 30 November 2022, so this period %3$s. The trend column compares the latest figure with where the band’s 2014 to 2019 straight-line path would have put it, so it strips out growth that was already happening. Each band holds a fifth of 2021 employment, the weights the fixed test plan uses; the overview uses the same bands. Occupations left out: %4$d without an exposure score, %5$d without enough history; %6$d split or merged occupations scored by the average of their parts.', 'ai-workwatch' ), $from, $a['month_name'], self::base_note( $a['base'] ), $a['skipped']['no_exposure'], $a['skipped']['short_history'], $a['skipped']['split_or_merged'] ) ) . '</p></details>';
			$h    .= self::bands( $a['quintiles'], self::NOUNS[ $ds ] ?? $ds, $a['month_name'] . ' ' . self::BASE_YEAR, $first );
			$first = false;
		}
		return $h . '</section>';
	}
}
