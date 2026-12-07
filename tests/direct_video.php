<?php
declare(strict_types=1);
require dirname(__DIR__).'/src/Core.php';
require dirname(__DIR__).'/src/Bot.php';
require dirname(__DIR__).'/src/Download.php';
function directCheck(bool $ok,string $label): void { if(!$ok) throw new RuntimeException($label); echo "PASS $label\n"; }
final class DirectVideoApi implements Zero\Api {
    public array $calls=[];
    public function call(string $method,array $params=[]): mixed { $this->calls[]=[$method,$params]; return ['message_id'=>500]; }
    public function last(): array { $calls=array_values(array_filter($this->calls,fn($c)=>in_array($c[0],['sendMessage','editMessageText'],true))); return end($calls)[1]??[]; }
    public function find(string $data): ?array { foreach($this->last()['reply_markup']['inline_keyboard']??[] as $row) foreach($row as $button) if(($button['callback_data']??'')===$data) return $button; return null; }
}
$root=sys_get_temp_dir().'/ciro-direct-'.bin2hex(random_bytes(5));
$config=new Zero\Config('123:fixture',[42],$root); $store=new Zero\Store($root); $api=new DirectVideoApi(); $bot=new Zero\Bot($config,$store,$api); $serial=0;
$click=function(string $data,int $user=42) use($bot,&$serial): void {
    $bot->handle(['update_id'=>++$serial,'callback_query'=>['id'=>'direct'.$serial,'from'=>['id'=>$user,'is_bot'=>false],
        'message'=>['message_id'=>500,'chat'=>['id'=>$user,'type'=>'private']],'data'=>$data]]);
};
try {
    foreach(['youtube',...Zero\adultServices()] as $service) {
        $click('custom:settings:'.$service); $button=$api->find('custom:directvideo:'.$service);
        directCheck($button!==null&&str_contains($button['text'],'❌')&&($button['style']??'')==='primary','direct video defaults off in the blue settings control for '.$service);
        directCheck(str_contains($api->last()['text'],'۷۲۰'),'the settings explain automatic quality selection');
        $click('custom:directvideo:'.$service);
        directCheck($store->get($service.'.direct_video')==='1'&&str_contains($api->find('custom:directvideo:'.$service)['text'],'✅'),'toggling direct video keeps the same service settings open: '.$service);
        $click('custom:directvideo:'.$service);
        directCheck($store->get($service.'.direct_video')==='0','the same switch turns direct video off: '.$service);
    }
    $click('custom:directvideo:youtube',7);
    directCheck($store->get('youtube.direct_video')==='0','ordinary users cannot enable automatic video');
    $click('custom:directvideo:instagram');
    directCheck($store->get('instagram.direct_video')==='','already-direct gallery services do not gain a meaningless quality switch');
    $click('custom:directvideo:youtube');
    directCheck($store->get('youtube.direct_video')==='1'&&$store->get('beeg.direct_video')==='0','a service switch never changes another downloader');
    directCheck(!$bot->ui->customizable('button','direct_video_toggle')&&!$bot->ui->customizable('text','direct_video_info'),'administrator controls stay out of public Personalization');
    $variants=[['id'=>'fixture','audio'=>true]];
    directCheck(Zero\Download::automaticQuality(['audio'=>[['id'=>'a']],1080=>$variants,360=>$variants,720=>$variants])===720,'automatic video prefers 720 over an available larger file');
    directCheck(Zero\Download::automaticQuality([240=>$variants,480=>$variants])===480,'automatic video selects the best lower quality when 720 is absent');
    directCheck(Zero\Download::automaticQuality([2160=>$variants,1080=>$variants])===1080,'a source with only high resolutions uses its smallest offered video');
    directCheck(Zero\Download::automaticQuality(['audio'=>[['id'=>'a']],'meta'=>['views'=>1]])===null,'audio-only metadata never becomes automatic video');
    directCheck(Zero\Download::automaticQuality([136=>$variants,720=>[]])===136,'native portrait resolution remains usable');
    $metadata=['duration'=>100,'formats'=>[
        ['format_id'=>'720','width'=>1280,'height'=>720,'vcodec'=>'avc1','acodec'=>'none','filesize'=>45000000],
        ['format_id'=>'360','width'=>640,'height'=>360,'vcodec'=>'avc1','acodec'=>'aac','tbr'=>800],
        ['format_id'=>'a','vcodec'=>'none','acodec'=>'aac','filesize'=>8000000],
    ]];
    directCheck(Zero\Download::automaticQuality(Zero\Download::qualityOptions($metadata,49000000))===360,'automatic size estimation includes the separate audio before choosing a video');
    directCheck(isset(Zero\Download::qualityOptions($metadata)[720]),'manual quality inspection retains the existing unfiltered choices');
    $metadata['formats'][1]['tbr']=5000;
    directCheck(Zero\Download::automaticQuality(Zero\Download::qualityOptions($metadata,49000000))===null,'all known oversized video candidates are rejected, including bitrate estimates');
} finally { $click=null; $bot=null; $store=null; gc_collect_cycles(); Zero\Download::clean($root); }
