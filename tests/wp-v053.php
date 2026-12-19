<?php
$GLOBALS['F']=0; function ok($c,$m){ echo ($c?"PASS ":"FAIL ").$m."\n"; if(!$c)$GLOBALS['F']++; }
global $wpdb;
AIWW_DB::maybe_upgrade();
ok((int)$wpdb->get_var("SHOW COLUMNS FROM ".AIWW_DB::t('items')." LIKE 'attempts'")!==null && version_compare(get_option('aiww_db_version'),'3','>='), 'DB upgraded to v3 with attempts column');
foreach(['items','ai_log','events','event_revisions'] as $t) $wpdb->query("TRUNCATE ".AIWW_DB::t($t));
$wpdb->query("DELETE FROM $wpdb->options WHERE option_name LIKE '%aiww_ai_%' OR option_name LIKE '%aiww_route%'");
AIWW_Settings::update(['ai_model'=>'','ai_model_triage'=>'','ai_model_extract'=>'','ai_model_verify'=>'','ai_daily_budget'=>5,'ai_monthly_budget'=>10,'ai_preferred_providers'=>'deepseek, qwen, mistralai','ai_items_per_run'=>20]);
AIWW_Settings::set_secret('openrouter_key','sk-test');
$j=json_decode(file_get_contents('__DIR__."/fixtures/openrouter-models.json"'),true); $models=[];
foreach($j['data'] as $m) $models[]=['id'=>$m['id'],'name'=>$m['name'],'in'=>$m['pricing']['prompt']*1e6,'out'=>$m['pricing']['completion']*1e6,'structured'=>in_array('structured_outputs',$m['supported_parameters']??[]),'context'=>$m['context_length']??0,'created'=>$m['created']??0];
set_transient('aiww_or_models',$models,DAY_IN_SECONDS);
$e=AIWW_Router::models_for('extract','',true); $v=AIWW_Router::models_for('verify',AIWW_Router::provider($e[0]),true); $t=AIWW_Router::models_for('triage','',true);
echo "triage: ".implode(', ',$t)."\nextract: ".implode(', ',$e)."\nverify: ".implode(', ',$v)."\n";
ok(AIWW_Router::provider($e[0])==='deepseek','extraction uses DeepSeek');
ok(AIWW_Router::provider($v[0])!=='deepseek' && !array_filter($v,fn($x)=>AIWW_Router::provider($x)==='deepseek'),'second opinion never DeepSeek when DeepSeek extracted');
ok(!array_filter(array_merge($t,$e,$v),fn($x)=>str_contains($x,':')),'no :batch/:free variants');
ok((int)get_option('aiww_route_n_extract',0)===0,'peek does not advance the explore counter');

// Loop protection: DeepSeek stalls (timeout), everything else works.
$GLOBALS['calls']=[]; $GLOBALS['mode']='ds_down';
add_filter('pre_http_request', function($p,$a,$u){
  if(!str_contains($u,'chat/completions')) return $p;
  $b=json_decode($a['body'],true); $name=$b['response_format']['json_schema']['name']; $GLOBALS['calls'][]=$name.'@'.$b['model'].'#t'.$a['timeout'];
  if($GLOBALS['mode']==='all_down' || ($GLOBALS['mode']==='ds_down' && str_starts_with($b['model'],'deepseek/'))) return new WP_Error('http_request_failed','cURL error 28: Operation timed out after 45000 milliseconds');
  if($name==='aiww_triage') $c=['relevant'=>true,'reason'=>'x'];
  else $c=['is_australian'=>true,'is_employment'=>true,'category'=>'reductions_announced','organisation'=>'InsureCo'.$GLOBALS['n'],'title'=>'cuts','summary'=>'s','announcement_date'=>'2026-12-18','effective_date'=>null,'au_jobs_min'=>20,'au_jobs_max'=>20,'global_jobs'=>null,'number_precision'=>'exact','ai_role'=>'primary','attribution'=>'reported_inference','attribution_quote'=>'','other_reasons'=>[],'change_status'=>'planned','scope'=>'national','industry'=>'Insurance','occupations'=>[],'evidence_quote'=>'InsureCo said 20 roles would go','confidence'=>'high'];
  return ['headers'=>[],'body'=>json_encode(['choices'=>[['message'=>['content'=>json_encode($c)]]],'usage'=>['prompt_tokens'=>100,'completion_tokens'=>20,'cost'=>0.0001]]),'response'=>['code'=>200,'message'=>'OK'],'cookies'=>[],'filename'=>null];
},10,3);
$add=new ReflectionMethod('AIWW_Engine','add_item'); $add->setAccessible(true);
for($i=1;$i<=4;$i++){ $GLOBALS['n']=$i; $add->invoke(null,"https://n.example.com/$i","InsureCo$i to cut 20 jobs","InsureCo$i said 20 roles would go as AI automates claims.",'N','2026-12-19 00:00:00'); }
echo AIWW_Engine::process_queue(),"\n";
$ds=array_filter($GLOBALS['calls'],fn($c)=>str_contains($c,'@deepseek/'));
echo implode("\n",$GLOBALS['calls']),"\n";
ok(count($ds)===2,'stalled DeepSeek tried twice, then skipped for the rest of the run (circuit breaker): '.count($ds));
ok(!array_filter($GLOBALS['calls'],fn($c)=>!str_ends_with($c,'#t45')),'every call has a 45s timeout');
echo json_encode($wpdb->get_results("SELECT id,status,attempts FROM ".AIWW_DB::t("items"))),"\n";
ok((int)$wpdb->get_var("SELECT COUNT(*) FROM ".AIWW_DB::t('items')." WHERE status='processed'")===4,'all 4 articles finished using fallback models');

// Everything down: articles retry next run, max 3 tries, then failed for good.
$wpdb->query("TRUNCATE ".AIWW_DB::t('items')); $GLOBALS['mode']='all_down';
$wpdb->query("DELETE FROM $wpdb->options WHERE option_name LIKE '%transient%aiww_ai_%'");
$add->invoke(null,"https://n.example.com/x","Bank to cut jobs","Bank said roles would go as AI.",'N','2026-12-19 00:00:00');
for($r=1;$r<=5;$r++){ $GLOBALS['calls']=[]; $msg=(new ReflectionClass('AIWW_OpenRouter'))->getProperty('failures'); $msg->setAccessible(true); $msg->setValue(null,[]);
  echo "run $r: ".AIWW_Engine::process_queue()." [".count($GLOBALS['calls'])." calls]\n";
  $row=$wpdb->get_row("SELECT status,attempts,note FROM ".AIWW_DB::t('items'),ARRAY_A); echo "   ".json_encode($row)."\n"; $runs[$r]=[$row,count($GLOBALS['calls'])]; }
ok($runs[1][0]['status']==='retry' && $runs[2][0]['status']==='retry','failed article is retried on the next run');
ok($runs[3][0]['status']==='failed' && (int)$runs[3][0]['attempts']===3,'after 3 tries it is marked failed');
ok($runs[4][1]===0 && $runs[5][1]===0,'failed article is never retried again (no loop)');
ok($runs[1][1]<=3,'each try uses at most 3 models: '.$runs[1][1]);
echo $GLOBALS['F']?"\n{$GLOBALS['F']} FAILED\n":"\nALL PASSED\n";
