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
    Zero\Mullvad::applyYoutube($config,Zero\Mullvad::routeFor($store,0));
    vpnCheck($config->youtubeProxy==='http://old-proxy:8080','Mullvad defaults off and preserves the existing YouTube proxy');
    $click('custom:settings:youtube');
    vpnCheck(in_array('custom:wg',array_column(array_merge(...$api->rows),'callback_data'),true),'YouTube settings open the Mullvad picker');
    $click('custom:settings:spotify');
    vpnCheck(!in_array('custom:wg',array_column(array_merge(...$api->rows),'callback_data'),true),'the pilot is exposed only for YouTube');
    $routes=['0123456789abcdef.us-atl-wg-001','abcdef0123456789.gb-lon-wg-001'];
    $store->set('mullvad.routes.youtube',json_encode($routes));
    vpnCheck(Zero\Mullvad::routeFor($store,2)===$routes[0]&&Zero\Mullvad::routeFor($store,3)===$routes[1],'two chosen devices are used by different YouTube jobs');
    $config->galleryProxy='http://social-proxy:8080';
    $config->youtubePotUrl='http://pot:4416';
    $job=clone $config;
    Zero\Mullvad::applyYoutube($job,Zero\Mullvad::routeFor($store,2));
    vpnCheck($job->youtubeProxy==='http://'.$routes[0].':route@mullvad:8181'&&$job->youtubePotUrl==='', 'YouTube uses the selected device and relay without a separate challenge provider');
    vpnCheck($config->youtubeProxy==='http://old-proxy:8080'&&$job->galleryProxy==='http://social-proxy:8080','a routed job does not change the other downloader configuration');
    $click('custom:wg:0000000000:0');
    vpnCheck(Zero\Mullvad::routes($store)===$routes,'a route command without its visible menu cannot change the active route');
    $click('custom:wg');
    $off=''; foreach(array_merge(...$api->rows) as $button) if(str_contains($button['text'],'خاموش')) $off=$button['callback_data'];
    vpnCheck($off!=='','the menu exposes a control that turns off all selected routes');
    $click($off,7);
    $click($off,42,501);
    vpnCheck(Zero\Mullvad::routes($store)===$routes,'other users and messages cannot turn the route off');
    $click($off);
    vpnCheck(Zero\Mullvad::routeFor($store,0)==='off','turning the route off from its menu restores normal routing');
} finally {
    unset($click,$bot,$store);
    gc_collect_cycles();
    Zero\Download::clean($storage);
}
