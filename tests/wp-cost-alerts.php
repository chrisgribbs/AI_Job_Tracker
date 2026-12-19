<?php AIWW_OpenRouter::account(true);
foreach ([[3,0.25,'normal'],[1.6,0.25,'near'],[1.2,0.25,'over']] as $c){ AIWW_Settings::update(['ai_monthly_budget'=>$c[0],'ai_daily_budget'=>$c[1]]); echo $c[2].': '.json_encode(AIWW_Dashboard::alerts())."\n"; }
AIWW_Settings::update(['credit_alert'=>7]); echo 'low credit: '.json_encode(AIWW_Dashboard::alerts())."\n";
AIWW_Settings::update(['ai_monthly_budget'=>3,'credit_alert'=>2]);
