<?php
define('ABSPATH','/'); define('AIWW_VERSION','0.6.0');
$POSTS=[]; $META=[]; $OPT=['permalink_structure'=>'/%postname%/']; $FLUSH=0; $RULES=[];
function __($s){return $s;} function get_option($k,$d=false){global $OPT;return $OPT[$k]??$d;} function update_option($k,$v){global $OPT;$OPT[$k]=$v;} function delete_option($k){global $OPT;unset($OPT[$k]);}
function get_post($id){global $POSTS;return $POSTS[$id]??null;} function has_shortcode($c,$t){return strpos($c,"[$t")!==false;}
function current_user_can(){return true;} function get_page_by_path($s){global $POSTS;foreach($POSTS as $p) if($p->post_name==$s) return $p; return null;}
class WPDB{public $posts='wp_posts'; function prepare($q,...$a){return [$q,$a];} function esc_like($s){return $s;} function get_var($q){global $POSTS; $needle=trim($q[1][0],'%'); foreach($POSTS as $p) if($p->post_type=='page'&&$p->post_status!='trash'&&strpos($p->post_content,$needle)!==false) return $p->ID; return 0;}}
$wpdb=new WPDB;
class T{function get_page_templates(){return ['page-blank'=>'Blank Canvas','page-no-title'=>'Page No Title','page-with-sidebar'=>'Page with Sidebar'];}} function wp_get_theme(){return new T;}
function wp_insert_post($a){global $POSTS;$id=count($POSTS)+10;$POSTS[$id]=(object)($a+['ID'=>$id]);return $id;}
function wp_update_post($a){global $POSTS;foreach($a as $k=>$v) $POSTS[$a['ID']]->$k=$v;}
function is_wp_error(){return false;} function get_post_meta($id,$k){global $META;return $META[$id][$k]??'';} function update_post_meta($id,$k,$v){global $META;$META[$id][$k]=$v;}
function get_page_uri($id){global $POSTS;return $POSTS[$id]->post_name;} function add_rewrite_rule($r,$q){global $RULES;$RULES[]=$r;} function flush_rewrite_rules(){global $FLUSH;$FLUSH++;}
require __DIR__ . '/../plugin/ai-workwatch/includes/class-aiww-app.php';
$f=0; function ok($c,$m){global $f; echo ($c?'PASS ':'FAIL ').$m."\n"; $f+=$c?0:1;}
// Page setup for [ai_workwatch_app], with WordPress stubbed. Run: php tests/app-pages.php
// 1. fresh site: creates one page with template, rules flushed
$m=AIWW_App::ensure_page(false); ok(count($POSTS)==1 && $POSTS[10]->post_name=='ai-jobs-tracker','creates page');
ok(($META[10]['_wp_page_template']??'')=='page-no-title','picks no-title template, not blank');
ok($FLUSH==1 && strpos(stripslashes(end($RULES)),'ai-jobs-tracker/(research|hypotheses|methodology|explorer|events')!==false,'adds section rules and flushes');
// 2. run again: no duplicate
AIWW_App::ensure_page(false); AIWW_App::ensure_page(true); ok(count($POSTS)==1,'never creates a second page');
// 3. repair: shortcode removed and drafted
$POSTS[10]->post_content='hello'; $POSTS[10]->post_status='draft'; AIWW_App::ensure_page(false);
ok(has_shortcode($POSTS[10]->post_content,'ai_workwatch_app') && $POSTS[10]->post_status=='draft','auto run restores shortcode, leaves status');
AIWW_App::ensure_page(true); ok($POSTS[10]->post_status=='publish','repair publishes');
// 4. existing user page with dashboard shortcode at slug
$POSTS=[]; $META=[]; $OPT=['permalink_structure'=>'/%postname%/'];
$POSTS[5]=(object)['ID'=>5,'post_type'=>'page','post_status'=>'publish','post_name'=>'ai-jobs-tracker','post_content'=>'Intro [ai_workwatch_dashboard]'];
AIWW_App::setup_once(); ok(count($POSTS)==1 && $POSTS[5]->post_content=='Intro [ai_workwatch_app]','swaps dashboard shortcode on existing page');
ok(($META[5]['_wp_page_template']??'')=='','leaves existing page template alone on auto run');
$n=count($POSTS); AIWW_App::setup_once(); ok($OPT['aiww_app_setup']==AIWW_VERSION,'setup runs once');
// 5. stale stored rules (section missing) trigger a flush even when the signature matches
$POSTS=[]; $META=[]; $OPT=['permalink_structure'=>'/%postname%/']; $FLUSH=0;
$POSTS[7]=(object)['ID'=>7,'post_type'=>'page','post_status'=>'publish','post_name'=>'ai-jobs-tracker','post_content'=>'[ai_workwatch_app]'];
$OPT['aiww_app_page']=7; AIWW_App::rewrites(); $n=$FLUSH;
$OPT['rewrite_rules']=['(.?.+?)/?$'=>'x']; AIWW_App::rewrites(); ok($FLUSH==$n+1,'flushes when stored rules lack the sections');
$OPT['rewrite_rules']=[end($RULES)=>'x']; $n=$FLUSH; AIWW_App::rewrites(); ok($FLUSH==$n,'no flush when rules are current');
$OPT['aiww_app_rewrite']='old'; AIWW_App::rewrites(); ok($FLUSH==$n+1,'flushes when the plugin version changes');
// 6. request safety net
global $wp; $wp=(object)['request'=>'ai-jobs-tracker/explorer'];
$v=AIWW_App::request(['pagename'=>'ai-jobs-tracker/explorer','error'=>'404']);
ok(($v['pagename']??'')=='ai-jobs-tracker' && ($v['aiww_view']??'')=='explorer' && !isset($v['error']),'serves a section even without its rewrite rule');
$wp->request='ai-jobs-tracker/nothing'; $v=AIWW_App::request(['pagename'=>'ai-jobs-tracker/nothing']); ok($v['pagename']=='ai-jobs-tracker/nothing','leaves unknown paths alone');
$wp->request='other-page'; $v=AIWW_App::request(['pagename'=>'other-page']); ok($v==['pagename'=>'other-page'],'leaves other pages alone');
exit($f?1:0);
