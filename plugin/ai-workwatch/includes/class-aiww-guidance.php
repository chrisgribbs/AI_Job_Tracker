<?php
/**
 * Career guidance and "What jobs is AI creating?".
 *
 * Two feed files, curated in the repo like research.json:
 *   data/guidance.json  Evidence-based steps for workers, school students
 *                       and university or TAFE students, with the official
 *                       tools that can help them. General information only.
 *   data/creation.json  Measured signals of AI-related job creation and the
 *                       kinds of roles appearing, each with a source.
 *
 * Announcements of AI-related hiring are not kept here: they are events,
 * coded to the codebook and reviewed like cuts, and the "New jobs" view
 * reads the verified ones from the events table. Only employer-linked
 * created jobs with a stated Australian number are counted.
 *
 * Every fact, signal and role must carry a source link or it is dropped.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class AIWW_Guidance {

	const GUIDANCE_OPT = 'aiww_guidance';
	const CREATION_OPT = 'aiww_creation';

	/** Categories that describe work being created or reshaped, in display order. */
	const CREATION_CATEGORIES = array( 'jobs_created', 'recruitment_expansion', 'transformation' );

	/** Work redesign and reskilling programs: shown on their own, never counted as jobs created. */
	const REDESIGN_CATEGORY = 'work_redesign';

	public static function init() {
		add_shortcode( 'ai_workwatch_careers', array( __CLASS__, 'careers' ) );
		add_shortcode( 'ai_workwatch_new_jobs', array( __CLASS__, 'new_jobs' ) );
	}

	/* ------------------------------- Feed ------------------------------- */

	/** Called from AIWW_Feed::sync(); adds its counts and errors to the report. */
	public static function sync( array $report ) {
		$files = array(
			'guidance' => array( 'data/guidance.json', self::GUIDANCE_OPT, 'clean_guidance' ),
			'creation' => array( 'data/creation.json', self::CREATION_OPT, 'clean_creation' ),
		);
		foreach ( $files as $key => $f ) {
			$json = AIWW_Feed::fetch_json( $f[0] );
			if ( is_wp_error( $json ) ) {
				$report['errors'][] = $json->get_error_message();
			} elseif ( is_array( $json ) ) {
				$clean = self::{ $f[2] }( $json );
				AIWW_Feed::save( $f[1], $clean );
				$report[ $key ] = 'guidance' === $key ? count( $clean['audiences'] ) : count( $clean['signals'] ) + count( $clean['roles'] );
			}
		}
		return $report;
	}

	/** A link is either an https URL or "#section" for a section of the app. */
	private static function link( $url ) {
		$url = trim( (string) $url );
		if ( preg_match( '/^#([a-z0-9-]+)$/', $url, $m ) ) {
			return $url;
		}
		return esc_url_raw( $url, array( 'https', 'http' ) );
	}

	private static function text( $v ) {
		return sanitize_textarea_field( (string) $v );
	}

	public static function clean_guidance( array $d ) {
		$out = array(
			'updated'    => sanitize_text_field( $d['updated'] ?? '' ),
			'intro'      => self::text( $d['intro'] ?? '' ),
			'disclaimer' => self::text( $d['disclaimer'] ?? '' ),
			'facts'      => array(),
			'audiences'  => array(),
			'questions'  => array(),
			'cautions'   => array(),
			'help'       => array(),
		);
		foreach ( array_slice( (array) ( $d['facts'] ?? array() ), 0, 20 ) as $f ) {
			$url = self::link( $f['url'] ?? '' );
			if ( '' === $url || empty( $f['text'] ) ) {
				continue;
			}
			$out['facts'][] = array(
				'text'   => self::text( $f['text'] ),
				'source' => sanitize_text_field( $f['source'] ?? '' ),
				'date'   => sanitize_text_field( $f['date'] ?? '' ),
				'url'    => $url,
			);
		}
		foreach ( array_slice( (array) ( $d['audiences'] ?? array() ), 0, 6 ) as $a ) {
			$id = sanitize_key( $a['id'] ?? '' );
			if ( '' === $id || empty( $a['label'] ) ) {
				continue;
			}
			$steps = array();
			foreach ( array_slice( (array) ( $a['steps'] ?? array() ), 0, 12 ) as $s ) {
				if ( empty( $s['title'] ) ) {
					continue;
				}
				$links = array();
				foreach ( (array) ( $s['links'] ?? array() ) as $l ) {
					$u = self::link( $l['url'] ?? '' );
					if ( '' !== $u && ! empty( $l['label'] ) ) {
						$links[] = array( 'label' => sanitize_text_field( $l['label'] ), 'url' => $u );
					}
				}
				$steps[] = array(
					'title' => sanitize_text_field( $s['title'] ),
					'text'  => self::text( $s['text'] ?? '' ),
					'links' => $links,
				);
			}
			$out['audiences'][] = array(
				'id'      => $id,
				'label'   => sanitize_text_field( $a['label'] ),
				'title'   => sanitize_text_field( $a['title'] ?? $a['label'] ),
				'summary' => self::text( $a['summary'] ?? '' ),
				'steps'   => $steps,
			);
		}
		foreach ( array( 'questions', 'cautions' ) as $k ) {
			foreach ( array_slice( (array) ( $d[ $k ] ?? array() ), 0, 12 ) as $q ) {
				if ( is_string( $q ) && '' !== trim( $q ) ) {
					$out[ $k ][] = self::text( $q );
				}
			}
		}
		foreach ( array_slice( (array) ( $d['help'] ?? array() ), 0, 20 ) as $h ) {
			$url = self::link( $h['url'] ?? '' );
			if ( '' === $url || empty( $h['name'] ) ) {
				continue;
			}
			$out['help'][] = array(
				'name' => sanitize_text_field( $h['name'] ),
				'who'  => sanitize_text_field( $h['who'] ?? '' ),
				'what' => self::text( $h['what'] ?? '' ),
				'url'  => $url,
			);
		}
		return $out;
	}

	public static function clean_creation( array $d ) {
		$kinds = array( 'measured', 'announced', 'projected' );
		$out   = array(
			'updated' => sanitize_text_field( $d['updated'] ?? '' ),
			'intro'   => self::text( $d['intro'] ?? '' ),
			'why_hard' => array(),
			'signals' => array(),
			'roles'   => array(),
		);
		foreach ( array_slice( (array) ( $d['why_hard'] ?? array() ), 0, 10 ) as $w ) {
			if ( is_string( $w ) && '' !== trim( $w ) ) {
				$out['why_hard'][] = self::text( $w );
			}
		}
		foreach ( array_slice( (array) ( $d['signals'] ?? array() ), 0, 20 ) as $s ) {
			$url = self::link( $s['url'] ?? '' );
			if ( '' === $url || empty( $s['label'] ) || ! isset( $s['value'] ) ) {
				continue;
			}
			$out['signals'][] = array(
				'label'  => sanitize_text_field( $s['label'] ),
				'value'  => sanitize_text_field( (string) $s['value'] ),
				'period' => sanitize_text_field( $s['period'] ?? '' ),
				'text'   => self::text( $s['text'] ?? '' ),
				'source' => sanitize_text_field( $s['source'] ?? '' ),
				'url'    => $url,
			);
		}
		foreach ( array_slice( (array) ( $d['roles'] ?? array() ), 0, 30 ) as $r ) {
			$url = self::link( $r['url'] ?? '' );
			if ( '' === $url || empty( $r['title'] ) ) {
				continue;
			}
			$out['roles'][] = array(
				'title'  => sanitize_text_field( $r['title'] ),
				'kind'   => in_array( $r['kind'] ?? '', $kinds, true ) ? $r['kind'] : 'measured',
				'what'   => self::text( $r['what'] ?? '' ),
				'source' => sanitize_text_field( $r['source'] ?? '' ),
				'url'    => $url,
			);
		}
		return $out;
	}

	/* ------------------------------ Render ------------------------------ */

	/** Resolves "#section" links to the app's own section URLs. */
	private static function href( $url ) {
		if ( '#' === substr( $url, 0, 1 ) && class_exists( 'AIWW_App' ) ) {
			$view = substr( $url, 1 );
			if ( isset( AIWW_App::views()[ $view ] ) ) {
				return esc_url( AIWW_App::url( $view ) );
			}
		}
		return esc_url( $url );
	}

	/** Opens in the same tab: a new tab is silently dropped where pop-ups are blocked. Back returns to the chosen audience tab. */
	private static function a( $url, $label, $class = '' ) {
		return '<a' . ( $class ? ' class="' . esc_attr( $class ) . '"' : '' ) . ' href="' . self::href( $url ) . '">' . esc_html( $label ) . '</a>';
	}

	private static function wrap( $h, $wrap ) {
		if ( ! $wrap ) {
			return $h;
		}
		wp_enqueue_style( 'aiww' );
		return '<div class="aiww aiww-auto">' . $h . '</div>';
	}

	/** The audience shown first: ?aiww_for=school links straight to a tab. */
	private static function chosen( array $audiences ) {
		$want = isset( $_GET['aiww_for'] ) ? sanitize_key( wp_unslash( $_GET['aiww_for'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification
		foreach ( $audiences as $a ) {
			if ( $a['id'] === $want ) {
				return $want;
			}
		}
		return $audiences ? $audiences[0]['id'] : '';
	}

	/** [ai_workwatch_careers]: guidance for workers and students. */
	public static function careers( $atts = array() ) {
		$a = shortcode_atts( array( 'wrap' => 1 ), $atts );
		$d = get_option( self::GUIDANCE_OPT );
		if ( empty( $d['audiences'] ) ) {
			return self::wrap( '<p class="aiww-empty">' . esc_html__( 'Career guidance has not been loaded yet.', 'ai-workwatch' ) . '</p>', $a['wrap'] );
		}
		$h = '';
		if ( $d['disclaimer'] ) {
			$h .= '<p class="aiww-disclaimer" role="note"><strong>' . esc_html__( 'General information only.', 'ai-workwatch' ) . '</strong> ' . esc_html( $d['disclaimer'] ) . '</p>';
		}

		// Audience switcher: real links, so it works without JavaScript and each tab can be shared.
		$cur = self::chosen( $d['audiences'] );
		$h  .= '<div class="aiww-panel aiww-guide"><div class="aiww-tabs" role="tablist" aria-label="' . esc_attr__( 'Choose what fits you', 'ai-workwatch' ) . '">';
		foreach ( $d['audiences'] as $aud ) {
			$sel = $aud['id'] === $cur;
			$h  .= '<a role="tab" id="aiww-tab-' . esc_attr( $aud['id'] ) . '" aria-controls="aiww-for-' . esc_attr( $aud['id'] ) . '" aria-selected="' . ( $sel ? 'true' : 'false' ) . '" href="' . esc_url( add_query_arg( 'aiww_for', $aud['id'] ) ) . '#aiww-for-' . esc_attr( $aud['id'] ) . '"'
				. ' onclick="var g=this.closest(\'.aiww-guide\');g.querySelectorAll(\'[role=tab]\').forEach(function(t){t.setAttribute(\'aria-selected\',t===this)},this);g.querySelectorAll(\'[role=tabpanel]\').forEach(function(p){p.hidden=p.id!==this.getAttribute(\'aria-controls\')},this);try{history.replaceState(null,\'\',this.href)}catch(e){}return false">'
				. esc_html( $aud['label'] ) . '</a>';
		}
		$h .= '</div>';
		foreach ( $d['audiences'] as $aud ) {
			$h .= '<section role="tabpanel" id="aiww-for-' . esc_attr( $aud['id'] ) . '" aria-labelledby="aiww-tab-' . esc_attr( $aud['id'] ) . '"' . ( $aud['id'] === $cur ? '' : ' hidden' ) . '>';
			$h .= '<h4 class="aiww-guide-title">' . esc_html( $aud['title'] ) . '</h4>';
			if ( $aud['summary'] ) {
				$h .= '<p class="aiww-guide-sum">' . esc_html( $aud['summary'] ) . '</p>';
			}
			$h .= '<ol class="aiww-steps">';
			foreach ( $aud['steps'] as $s ) {
				$h .= '<li><strong>' . esc_html( $s['title'] ) . '</strong>' . ( $s['text'] ? '<p>' . esc_html( $s['text'] ) . '</p>' : '' );
				if ( $s['links'] ) {
					$h .= '<p class="aiww-step-links">' . implode( ' · ', array_map( static function ( $l ) {
						return self::a( $l['url'], $l['label'] );
					}, $s['links'] ) ) . '</p>';
				}
				$h .= '</li>';
			}
			$h .= '</ol></section>';
		}
		$h .= '</div>';

		// What the evidence says.
		if ( $d['facts'] ) {
			$h .= '<section class="aiww-panel"><h3>' . esc_html__( 'What the evidence says so far', 'ai-workwatch' ) . '</h3><ul class="aiww-facts-list">';
			foreach ( $d['facts'] as $f ) {
				$cite = trim( $f['source'] . ( $f['date'] ? ', ' . $f['date'] : '' ), ', ' );
				$h   .= '<li><p>' . esc_html( $f['text'] ) . '</p><span class="aiww-src">' . self::a( $f['url'], '' !== $cite ? $cite : __( 'Source', 'ai-workwatch' ) ) . '</span></li>';
			}
			$h .= '</ul></section>';
		}

		// Questions and cautions side by side.
		if ( $d['questions'] || $d['cautions'] ) {
			$h .= '<div class="aiww-grid-2">';
			if ( $d['questions'] ) {
				$h .= '<section class="aiww-panel"><h3>' . esc_html__( 'Questions to ask about any job or course', 'ai-workwatch' ) . '</h3><ul class="aiww-check">';
				foreach ( $d['questions'] as $q ) {
					$h .= '<li>' . esc_html( $q ) . '</li>';
				}
				$h .= '</ul></section>';
			}
			if ( $d['cautions'] ) {
				$h .= '<section class="aiww-panel"><h3>' . esc_html__( 'Be wary of', 'ai-workwatch' ) . '</h3><ul class="aiww-warn-list">';
				foreach ( $d['cautions'] as $c ) {
					$h .= '<li>' . esc_html( $c ) . '</li>';
				}
				$h .= '</ul></section>';
			}
			$h .= '</div>';
		}

		// Where to get help.
		if ( $d['help'] ) {
			$h .= '<section class="aiww-panel"><h3>' . esc_html__( 'Free, independent places to get help', 'ai-workwatch' ) . '</h3><div class="aiww-help">';
			foreach ( $d['help'] as $x ) {
				$h .= '<a class="aiww-help-card" href="' . self::href( $x['url'] ) . '"><strong>' . esc_html( $x['name'] ) . '</strong>'
					. ( $x['who'] ? '<span class="aiww-meta">' . esc_html( $x['who'] ) . '</span>' : '' )
					. '<span>' . esc_html( $x['what'] ) . '</span></a>';
			}
			$h .= '</div></section>';
		}
		if ( $d['updated'] ) {
			$h .= '<p class="aiww-note">' . esc_html( sprintf( __( 'Guidance reviewed %s. Every figure links to its source; check the source before relying on it.', 'ai-workwatch' ), $d['updated'] ) ) . '</p>';
		}
		return self::wrap( $h, $a['wrap'] );
	}

	/** [ai_workwatch_new_jobs]: what jobs AI is creating, on the evidence. */
	public static function new_jobs( $atts = array() ) {
		$a     = shortcode_atts( array( 'wrap' => 1 ), $atts );
		$d     = get_option( self::CREATION_OPT );
		$stats = class_exists( 'AIWW_Events' ) ? AIWW_Events::stats() : array();
		$h     = '';

		// The count, under the same rules as cuts.
		$created = (int) ( $stats['created_total'] ?? 0 );
		$h      .= '<div class="aiww-panel aiww-panel-hero"><div class="aiww-counter">'
			. '<div class="aiww-cell big pos"><span class="aiww-num">' . esc_html( number_format_i18n( $created ) ) . '</span><span class="aiww-lbl">' . esc_html__( 'Australian jobs created, as stated by employers that link them to AI', 'ai-workwatch' ) . '</span></div>'
			. '</div><p class="aiww-note">' . esc_html__( 'Counted with the same rules as job cuts: the employer itself links the jobs to AI, states a number of Australian jobs, and an editor has checked the source. Announcements without a number are listed below but not counted, so this figure understates new work.', 'ai-workwatch' ) . '</p></div>';

		if ( ! empty( $d['signals'] ) ) {
			$h .= '<section class="aiww-panel"><h3>' . esc_html__( 'What the data shows', 'ai-workwatch' ) . '</h3><div class="aiww-signals">';
			foreach ( $d['signals'] as $s ) {
				$h .= '<div class="aiww-signal"><span class="aiww-lbl">' . esc_html( $s['label'] ) . '</span><span class="aiww-num">' . esc_html( $s['value'] ) . '</span>'
					. ( $s['period'] ? '<span class="aiww-meta">' . esc_html( $s['period'] ) . '</span>' : '' )
					. ( $s['text'] ? '<p>' . esc_html( $s['text'] ) . '</p>' : '' )
					. '<span class="aiww-src">' . self::a( $s['url'], $s['source'] ? $s['source'] : __( 'Source', 'ai-workwatch' ) ) . '</span></div>';
			}
			$h .= '</div></section>';
		}

		if ( ! empty( $d['roles'] ) ) {
			$kinds = array(
				'measured'  => __( 'Seen in job ads', 'ai-workwatch' ),
				'announced' => __( 'Announced by employers', 'ai-workwatch' ),
				'projected' => __( 'Forecast', 'ai-workwatch' ),
			);
			$h .= '<section class="aiww-panel"><h3>' . esc_html__( 'Kinds of work AI is creating', 'ai-workwatch' ) . '</h3><div class="aiww-studies">';
			foreach ( $d['roles'] as $r ) {
				$h .= '<article class="aiww-study kind-' . esc_attr( $r['kind'] ) . '"><div class="aiww-meta"><span class="aiww-tag">' . esc_html( $kinds[ $r['kind'] ] ) . '</span></div>'
					. '<h4>' . esc_html( $r['title'] ) . '</h4><p>' . esc_html( $r['what'] ) . '</p>'
					. '<span class="aiww-src">' . self::a( $r['url'], $r['source'] ? $r['source'] : __( 'Source', 'ai-workwatch' ) ) . '</span></article>';
			}
			$h .= '</div></section>';
		}

		// Verified announcements, from the reviewed events.
		if ( class_exists( 'AIWW_Public' ) ) {
			$h .= '<section class="aiww-panel"><h3>' . esc_html__( 'Verified employer announcements', 'ai-workwatch' ) . '</h3>';
			$any = false;
			foreach ( self::CREATION_CATEGORIES as $cat ) {
				$list = AIWW_Public::events( array( 'wrap' => 0, 'limit' => 50, 'category' => $cat ) );
				if ( false === strpos( $list, 'aiww-empty' ) ) {
					$h  .= $list;
					$any = true;
				}
			}
			if ( ! $any ) {
				$h .= '<p class="aiww-empty">' . esc_html__( 'No AI-related hiring announcements have been verified yet.', 'ai-workwatch' ) . '</p>';
			}
			$h .= '</section>';

			$redesign = AIWW_Public::events( array( 'wrap' => 0, 'limit' => 50, 'category' => self::REDESIGN_CATEGORY ) );
			if ( false === strpos( $redesign, 'aiww-empty' ) ) {
				$h .= '<section class="aiww-panel"><h3>' . esc_html__( 'Work redesign and reskilling', 'ai-workwatch' ) . '</h3>'
					. '<p>' . esc_html__( 'Programs where employers say they are redesigning work or reskilling staff for AI, with no jobs created or cut. Employers name AI here far more often than when they announce cuts. These are not counted as new jobs.', 'ai-workwatch' ) . '</p>'
					. $redesign . '</section>';
			}
		}

		if ( ! empty( $d['why_hard'] ) ) {
			$h .= '<section class="aiww-panel"><h3>' . esc_html__( 'Why new jobs are harder to count than cuts', 'ai-workwatch' ) . '</h3><ul class="aiww-check">';
			foreach ( $d['why_hard'] as $w ) {
				$h .= '<li>' . esc_html( $w ) . '</li>';
			}
			$h .= '</ul></section>';
		}
		if ( empty( $d ) ) {
			$h .= '<p class="aiww-empty">' . esc_html__( 'The job creation evidence has not been loaded yet.', 'ai-workwatch' ) . '</p>';
		} elseif ( $d['updated'] ) {
			$h .= '<p class="aiww-note">' . esc_html( sprintf( __( 'Evidence reviewed %s. Figures are as published by each source; follow the links for method and limits.', 'ai-workwatch' ), $d['updated'] ) ) . '</p>';
		}
		return self::wrap( $h, $a['wrap'] );
	}
}
