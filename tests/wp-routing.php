<?php
// Run inside WordPress: wp eval-file tests/wp-routing.php (uses mocked OpenRouter responses; resets AIWW tables).
$GLOBALS['F']=0; function ok($c,$m){ echo ($c?"PASS ":"FAIL ").$m."\n"; if(!$c)$GLOBALS['F']++; }
global $wpdb;
foreach(['items','ai_log','events','event_revisions'] as $t) $wpdb->query("TRUNCATE ".AIWW_DB::t($t));
$wpdb->query("DELETE FROM $wpdb->options WHERE option_name LIKE '%aiww_ai_%' OR option_name LIKE '%aiww_route%'");
AIWW_Settings::update(['ai_model'=>'','ai_model_triage'=>'','ai_model_extract'=>'','ai_model_verify'=>'','ai_daily_budget'=>5,'ai_monthly_budget'=>10,'ai_preferred_providers'=>'deepseek, qwen, mistralai']);
AIWW_Settings::set_secret('openrouter_key','sk-test');
$models = [
 ['id'=>'tiny/nano','name'=>'Nano','in'=>0.02,'out'=>0.05,'structured'=>true,'context'=>32000],
 ['id'=>'qwen/q-small','name'=>'Qwen small','in'=>0.05,'out'=>0.2,'structured'=>true,'context'=>128000],
 ['id'=>'deepseek/ds-chat','name'=>'DeepSeek','in'=>0.3,'out'=>1.1,'structured'=>true,'context'=>128000],
 ['id'=>'mistralai/m-medium','name'=>'Mistral M','in'=>0.4,'out'=>2.0,'structured'=>true,'context'=>128000],
 ['id'=>'big/frontier','name'=>'Frontier','in'=>3,'out'=>15,'structured'=>true,'context'=>200000],
 ['id'=>'free/x:free','name'=>'Free','in'=>0,'out'=>0,'structured'=>true,'context'=>32000],
 ['id'=>'json/only','name'=>'JSON only','in'=>0.1,'out'=>0.1,'structured'=>false,'context'=>32000],
];
set_transient('aiww_or_models',$models,DAY_IN_SECONDS);
$t = AIWW_Router::models_for('triage'); $e = AIWW_Router::models_for('extract'); $v = AIWW_Router::models_for('verify','mistralai');
echo "triage: ".implode(', ',$t)."\nextract: ".implode(', ',$e)."\nverify(excl mistralai): ".implode(', ',$v)."\n";
ok($t[0]==='tiny/nano', 'triage picks the cheapest capable model');
ok($e[0]==='mistralai/m-medium', 'extract picks strongest within price ceiling, not frontier');
ok(!in_array('big/frontier',$e) && !in_array('free/x:free',$t) && !in_array('json/only',$t), 'over-ceiling, free and non-strict models excluded');
ok(!in_array('mistralai/m-medium',$v), 'verify excludes the extractor provider');
ok(count(array_unique(array_map(['AIWW_Router','provider'],$e)))===count($e), 'fallbacks come from different providers');
// learning: mistral keeps failing -> demoted
for($i=0;$i<12;$i++) $wpdb->insert(AIWW_DB::t('ai_log'),['model'=>'mistralai/m-medium','purpose'=>'extract','ok'=>$i<3?1:0,'created_at'=>current_time('mysql',true)]);
AIWW_Router::flush(); update_option('aiww_route_n_extract',0);
ok(AIWW_Router::models_for('extract')[0]!=='mistralai/m-medium', 'failing model drops out: now '.AIWW_Router::models_for('extract')[0]);
$wpdb->query("TRUNCATE ".AIWW_DB::t('ai_log')); AIWW_Router::flush();
// override
AIWW_Settings::update(['ai_model_extract'=>'big/frontier']); ok(AIWW_Router::models_for('extract')[0]==='big/frontier','manual override wins'); AIWW_Settings::update(['ai_model_extract'=>'']);
// pipeline
$GLOBALS['calls']=[];
add_filter('pre_http_request', function($p,$a,$u){
  if(!str_contains($u,'chat/completions')) return $p;
  $b=json_decode($a['body'],true); $name=$b['response_format']['json_schema']['name']; $GLOBALS['calls'][]=$name.'@'.$b['model'].'#'.$b['max_tokens'];
  if($name==='aiww_triage') $c=['relevant'=>str_contains($b['messages'][1]['content'],'InsureCo'),'reason'=>'x'];
  else $c=['is_australian'=>true,'is_employment'=>true,'category'=>'reductions_announced','organisation'=>'InsureCo','title'=>'cuts','summary'=>'s','announcement_date'=>null,'effective_date'=>null,'au_jobs_min'=>120,'au_jobs_max'=>120,'global_jobs'=>null,'number_precision'=>'exact','ai_role'=>'primary','attribution'=>'employer_stated','attribution_quote'=>'InsureCo said 120 roles would go as artificial intelligence automates claims','other_reasons'=>[],'change_status'=>str_contains($b['model'],'mistral')?'planned':'occurred','scope'=>'national','industry'=>'Insurance','occupations'=>[],'evidence_quote'=>'InsureCo said 120 roles would go','confidence'=>'high'];
  return ['headers'=>[],'body'=>json_encode(['choices'=>[['message'=>['content'=>json_encode($c)]]],'usage'=>['prompt_tokens'=>100,'completion_tokens'=>20,'cost'=>0.0001]]),'response'=>['code'=>200,'message'=>'OK'],'cookies'=>[],'filename'=>null];
},10,3);
$add=new ReflectionMethod('AIWW_Engine','add_item'); $add->setAccessible(true);
$add->invoke(null,'https://n.example.com/1','InsureCo to cut 120 jobs due to AI','InsureCo said 120 roles would go as artificial intelligence automates claims.','N','2026-12-19 00:00:00');
$add->invoke(null,'https://n.example.com/2','Opinion: AI and the future of jobs','Will AI take our jobs? Some think so.','N','2026-12-19 00:00:00');
echo AIWW_Engine::process_queue(),"\n"; echo implode("\n",$GLOBALS['calls']),"\n";
$tri = array_filter($GLOBALS['calls'],fn($c)=>str_starts_with($c,'aiww_triage')); $ext=array_filter($GLOBALS['calls'],fn($c)=>str_starts_with($c,'aiww_extract')); $ver=array_filter($GLOBALS['calls'],fn($c)=>str_starts_with($c,'aiww_verify'));
ok(count($tri)===2 && count($ext)===1 && count($ver)===1, 'opinion piece stopped at triage; relevant one extracted and verified');
ok(str_contains(reset($tri),'#80'), 'triage capped at 80 output tokens');
$ev=$wpdb->get_row("SELECT * FROM ".AIWW_DB::t('events')." WHERE origin='ai'",ARRAY_A);
echo $ev['review_note'],"\n";
ok($ev && $ev['review_status']==='pending' && str_contains($ev['review_note'],'DISAGREES on occurred/planned'), 'second-opinion disagreement flagged, event still pending');
ok((int)$wpdb->get_var("SELECT COUNT(DISTINCT purpose) FROM ".AIWW_DB::t('ai_log'))===3, 'log records triage/extract/verify separately');
echo $GLOBALS['F']?"\n{$GLOBALS['F']} FAILED\n":"\nALL PASSED\n";
