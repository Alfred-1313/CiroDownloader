<?php
declare(strict_types=1);
require dirname(__DIR__).'/src/Core.php';
require dirname(__DIR__).'/src/Bot.php';
require dirname(__DIR__).'/src/Download.php';

function vpnCheck(bool $ok,string $label): void
{
    if(!$ok) throw new RuntimeException($label);
    echo "PASS $label\n";
}

$storage=sys_get_temp_dir().'/ciro-mullvad-'.bin2hex(random_bytes(5));
$config=new Zero\Config('123:fixture',[42],$storage,youtubeProxy:'http://old-proxy:8080');
$store=new Zero\Store($storage);
$api=new class implements Zero\Api {
    public array $rows=[];
    public function call(string $method,array $params=[]): mixed
    {
        if(isset($params['reply_markup'])) $this->rows=$params['reply_markup']['inline_keyboard'];
        return ['message_id'=>500];
    }
};
$bot=new Zero\Bot($config,$store,$api);
$click=static function(string $data,int $user=42,int $message=500) use($bot): void {
    $bot->handle(['callback_query'=>['id'=>'wg','from'=>['id'=>$user],'message'=>['message_id'=>$message,
        'chat'=>['id'=>$user,'type'=>'private']],'data'=>$data]]);
};
try {
    Zero\Mullvad::applyYoutube($config,$store);
    vpnCheck($config->youtubeProxy==='http://old-proxy:8080','Mullvad defaults off and preserves the existing YouTube proxy');
    $click('custom:settings:youtube');
    vpnCheck(in_array('custom:wg',array_column(array_merge(...$api->rows),'callback_data'),true),'YouTube settings open the Mullvad picker');
    $click('custom:settings:spotify');
    vpnCheck(!in_array('custom:wg',array_column(array_merge(...$api->rows),'callback_data'),true),'the pilot is exposed only for YouTube');
    $store->set('mullvad.route.youtube','us-atl-wg-001');
    $config->galleryProxy='http://social-proxy:8080';
    $config->youtubePotUrl='http://pot:4416';
    $job=clone $config;
    Zero\Mullvad::applyYoutube($job,$store);
    vpnCheck($job->youtubeProxy==='http://us-atl-wg-001:route@mullvad:8181'&&$job->youtubePotUrl==='', 'YouTube uses the selected relay without a separate challenge provider');
    vpnCheck($config->youtubeProxy==='http://old-proxy:8080'&&$job->galleryProxy==='http://social-proxy:8080','a routed job does not change the other downloader configuration');
    $click('custom:wg:save:off');
    vpnCheck(Zero\Mullvad::selected($store)==='us-atl-wg-001','a route command without its visible menu cannot change the active route');
    $click('custom:wg');
    $click('custom:wg:save:off',7);
    $click('custom:wg:save:off',42,501);
    vpnCheck(Zero\Mullvad::selected($store)==='us-atl-wg-001','other users and messages cannot turn the route off');
    $click('custom:wg:save:off');
    vpnCheck(Zero\Mullvad::selected($store)==='off','turning the route off from its menu restores normal routing');
} finally {
    unset($click,$bot,$store);
    gc_collect_cycles();
    Zero\Download::clean($storage);
}
