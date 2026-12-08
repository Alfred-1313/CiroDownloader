<?php
declare(strict_types=1);
require dirname(__DIR__).'/src/Core.php';
require dirname(__DIR__).'/src/Bot.php';
umask(0077);
$config=Zero\Config::load(); $store=new Zero\Store($config->storage); Zero\ErrorAlerts::boot($config,$store);
$lock=Zero\lockProcess($config->storage.'/poller.lock');
$api=new Zero\Telegram($config); $bot=new Zero\Bot($config,$store,$api);
$mullvad=new Zero\MullvadPanel($bot,new Zero\Personalization($bot));
$groups=new Zero\GroupSupport($bot); $groups->initializePollerIdentity($api->call('getMe'));
$webhook=$api->call('getWebhookInfo');
if(!empty($webhook['url'])) throw new RuntimeException('Webhook is configured. Remove it before starting this polling bot.');

$lastHeartbeat=0;
while(true) {
    try {
        if(time()-$lastHeartbeat>=10) {
            $lastHeartbeat=time();
            $store->set('poller_heartbeat',(string)$lastHeartbeat);
            $store->query("DELETE FROM settings WHERE key GLOB 'cookie.parts.*' AND (CASE WHEN json_valid(value) THEN CAST(json_extract(value,'$.time') AS INTEGER) ELSE 0 END)<=?",[$lastHeartbeat-120]);
        }
        // A restored database must pass host health checks before any new Telegram side effects.
        if($store->get('database.restore.active','0')==='1') { usleep(200000); continue; }
        $groups->syncHelpButtons();
        Zero\MusicSearch::register($api,$store,$bot->ui);
        $updates=$api->call('getUpdates',['offset'=>(int)$store->get('offset','0'),'timeout'=>$mullvad->tick()?5:30,'allowed_updates'=>['message','callback_query','inline_query','channel_post']]);
        foreach($updates as $update) {
            try { $bot->handle($update); }
            catch(Throwable $e) { Zero\ErrorAlerts::event('Update failed: '.get_class($e)); }
            // Queued jobs have a unique update_id, so redeliveries cannot duplicate downloads.
            $store->set('offset',(string)($update['update_id']+1));
        }
    } catch(Throwable $e) { Zero\ErrorAlerts::event('Polling failed: '.get_class($e)); sleep(5); }
}
