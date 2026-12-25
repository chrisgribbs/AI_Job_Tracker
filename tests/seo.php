<?php
// Search titles, descriptions, structured data and sitemap URLs for the tracker sections, with WordPress stubbed. Run: php tests/seo.php
define('ABSPATH','/'); define('AIWW_VERSION','0.11.4'); define('AIWW_METHOD_VERSION','2.1');
$OPT=['permalink_structure'=>'/%postname%/','aiww_app_page'=>7,'aiww_feed_last'=>['time'=>'2026-12-21 06:00:00','ok'=>1]]; $QV=''; $ADMIN=false; $HOOKS=[];
function __($s){return $s;} function esc_html__($s){return $s;} function esc_attr($s){return htmlspecialchars($s,ENT_QUOTES);} function esc_html($s){return htmlspecialchars($s);}
function get_option($k,$d=false){global $OPT;return $OPT[$k]??$d;} function update_option($k,$v){global $OPT;$OPT[$k]=$v;}
function add_filter($h,$c,$p=10,$a=1){global $HOOKS;$HOOKS[$h][]=$c;} function add_action($h,$c,$p=10,$a=1){add_filter($h,$c);} function add_shortcode(){}
function is_admin(){global $ADMIN;return $ADMIN;} function is_page($id=null){return $id==7;} function get_query_var($k){global $QV;return $QV;}
function sanitize_key($s){return strtolower(preg_replace('/[^a-z0-9_\-]/i','',$s));} function get_permalink($id=0){return 'https://ex.com/ai-jobs-tracker/';}
function trailingslashit($s){return rtrim($s,'/').'/';} function add_query_arg($k,$v=null,$u=''){ if(is_array($k)){$u=$v;$q=http_build_query($k);} else $q=$k.'='.$v; return $u.(strpos($u,'?')===false?'?':'&').$q;}
function home_url($p=''){return 'https://ex.com'.$p;} function get_bloginfo(){return 'Dr Chris Gribble';} function rest_url($p){return 'https://ex.com/wp-json/'.$p;}
function mysql2date($f,$t){return date('c',strtotime($t));} function wp_json_encode($d,$f=0){return json_encode($d,$f);} function get_post_status($id){return 'publish';}
function get_gmt_from_date($t){return $t;}
class AIWW_Settings{static function get($k){return $k=='brand_name'?'AI WorkWatch':'';}}
require __DIR__.'/../plugin/ai-workwatch/includes/class-aiww-app.php';
require __DIR__.'/../plugin/ai-workwatch/includes/class-aiww-seo.php';
$f=0; function ok($c,$m){global $f; echo ($c?'PASS ':'FAIL ').$m."\n"; $f+=$c?0:1;}
AIWW_App::init(); AIWW_SEO::init();
// 1. every section has a title, H1 and a description that fits in a search snippet
foreach(array_keys(AIWW_App::views()) as $v){ $c=AIWW_SEO::copy()[$v]??[];
  ok(!empty($c['title'])&&!empty($c['h1'])&&!empty($c['desc']),"$v has title, h1 and description");
  ok(mb_strlen($c['desc'])>=70&&mb_strlen($c['desc'])<=160,"$v description is 70-160 chars (".mb_strlen($c['desc']).")");
  ok(mb_strlen($c['title'])<=65,"$v title fits in a search result (".mb_strlen($c['title']).")"); }
ok(count(array_unique(array_column(AIWW_SEO::copy(),'title')))==count(AIWW_App::views()),'titles are unique');
ok(count(array_unique(array_column(AIWW_SEO::copy(),'desc')))==count(AIWW_App::views()),'descriptions are unique');
// 2. title filter and head output on a section
$QV='events'; $parts=['title'=>'AI Jobs Tracker','site'=>'Dr Chris Gribble'];
foreach($HOOKS['document_title_parts'] as $cb) $parts=call_user_func($cb,$parts);
ok($parts['title']==AIWW_SEO::get('title','events'),'search title is the section title');
ob_start(); AIWW_SEO::head(); $head=ob_get_clean();
ok(strpos($head,'<meta name="description" content="Every Australian job cut')!==false,'meta description printed');
preg_match('#<script type="application/ld\+json">(.*)</script>#',$head,$m); $j=json_decode($m[1],true);
ok($j && $j['@context']=='https://schema.org','JSON-LD parses');
$types=array_column($j['@graph'],'@type'); ok($types==['CollectionPage','BreadcrumbList','Dataset'],'events has page, breadcrumb and dataset');
ok($j['@graph'][0]['url']=='https://ex.com/ai-jobs-tracker/events/','page url is the section url');
ok(count($j['@graph'][1]['itemListElement'])==3,'three-level breadcrumb');
ok($j['@graph'][2]['license']=='https://creativecommons.org/licenses/by/4.0/' && count($j['@graph'][2]['distribution'])==2,'dataset has licence and JSON and CSV downloads');
$QV='occupations'; ob_start(); AIWW_SEO::head(); $h2=ob_get_clean(); preg_match('#ld\+json">(.*)</script>#',$h2,$m); $j=json_decode($m[1],true);
ok(!in_array('Dataset',array_column($j['@graph'],'@type')),'no dataset on occupations');
// 3. social tags and SEO plugin canonical follow the section
$t=AIWW_SEO::jetpack_tags(['og:description'=>'Visit the post for more.']); ok($t['og:description']==AIWW_SEO::get('desc','occupations') && $t['og:url']=='https://ex.com/ai-jobs-tracker/occupations/','Jetpack OG tags replaced');
ok(AIWW_SEO::seo_url('https://ex.com/ai-jobs-tracker/')=='https://ex.com/ai-jobs-tracker/occupations/','Yoast/Rank Math canonical is the section');
$JP=function($m)use(&$HOOKS){foreach($HOOKS['jetpack_seo_meta_tags']??[] as $cb)$m=call_user_func($cb,$m);return $m;};
ok($JP(['description'=>'About the page','robots'=>'x'])===['robots'=>'x'],'Jetpack does not print a second description on tracker pages');
// 4. overview and pages outside the tracker
$QV=''; $parts=['title'=>'AI Jobs Tracker']; foreach($HOOKS['document_title_parts'] as $cb) $parts=call_user_func($cb,$parts);
ok($parts['title']==AIWW_SEO::get('title','overview'),'overview gets keyword title');
ob_start(); AIWW_SEO::head(); $h=ob_get_clean(); preg_match('#ld\+json">(.*)</script>#',$h,$m); $j=json_decode($m[1],true);
ok($j['@graph'][0]['@type']=='WebPage' && count($j['@graph'][1]['itemListElement'])==2,'overview is a WebPage with two-level breadcrumb');
$ADMIN=true; ob_start(); AIWW_SEO::head(); ok(ob_get_clean()==='','nothing printed in admin');
ok(AIWW_SEO::seo_desc('x')==='x','other pages keep their own description'); ok($JP(['description'=>'x'])===['description'=>'x'],'other pages keep the Jetpack description'); $ADMIN=false;
// 5. sitemap lists every section but the overview
$u=AIWW_SEO::section_urls(); ok(count($u)==count(AIWW_App::views())-1 && in_array('https://ex.com/ai-jobs-tracker/methodology/',$u),'sitemap has the section URLs');
$OPT['aiww_app_page']=0; ok(AIWW_SEO::section_urls()===[],'no sitemap entries without a tracker page');
echo $f?"\n$f failed\n":"\nAll passed\n"; exit($f?1:0);
