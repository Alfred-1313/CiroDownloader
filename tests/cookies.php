<?php
declare(strict_types=1);
require dirname(__DIR__).'/src/Core.php';
require dirname(__DIR__).'/src/Bot.php';
require dirname(__DIR__).'/src/Download.php';

final class CookieApi implements Zero\FileApi {
    public array $calls=[];
    public string $content='';
    public int $downloads=0;
    public bool $failDownload=false;
    public bool $failDelete=false;
    public bool $missingPanel=false;
    public int $nextMessage=1000;
    public ?int $reportedSize=null;
    public array $replyMessages=[];
    public function call(string $method,array $params=[]): mixed {
        $this->calls[]=[$method,$params];
        if(str_starts_with($method,'edit')&&isset($this->replyMessages[$params['message_id']??0])) throw new RuntimeException('Cannot edit a reply-keyboard message',400);
        if($method==='getFile') return ['file_path'=>'documents/export.txt','file_size'=>$this->reportedSize??strlen($this->content)];
        if($method==='deleteMessage'&&$this->failDelete) throw new RuntimeException('Simulated deletion failure');
        if($method==='editMessageText'&&$this->missingPanel) { $this->missingPanel=false; throw new RuntimeException('Missing panel',404); }
        if($method==='sendMessage') {
            $id=++$this->nextMessage;
            if(isset($params['reply_markup']['keyboard'])) $this->replyMessages[$id]=true;
            return ['message_id'=>$id];
        }
        return true;
    }
    public function downloadFile(string $filePath,int $maxBytes): string {
        $this->downloads++;
        if($this->failDownload||strlen($this->content)>$maxBytes) throw new RuntimeException('Simulated file download failure');
        return $this->content;
    }
}
function expect(bool $ok,string $message): void {
    if(!$ok) throw new RuntimeException($message);
    echo "PASS $message\n";
}
function callback(int $user,string $action): array {
    return ['callback_query'=>['id'=>'test','from'=>['id'=>$user],
        'message'=>['message_id'=>900,'chat'=>['id'=>$user,'type'=>'private']],'data'=>$action]];
}
function document(int $user,string $name='youtube-cookies.txt',int $size=300): array {
    return ['message'=>['from'=>['id'=>$user],'chat'=>['id'=>$user,'type'=>'private'],'message_id'=>123,
        'document'=>['file_id'=>'fake-document','file_name'=>$name,'file_size'=>$size]]];
}
$temp=sys_get_temp_dir().'/ciro-cookie-test-'.bin2hex(random_bytes(6));
mkdir($temp,0700);
try {
    $config=new Zero\Config('123:test',[42],$temp);
    $store=new Zero\Store($temp); $api=new CookieApi(); $bot=new Zero\Bot($config,$store,$api);
    $old="# Netscape HTTP Cookie File\n.youtube.com\tTRUE\t/\tTRUE\t2147483647\tSID\tFAKE_OLD_SESSION\n";
    // The same account exported again (Google rotates auxiliary cookies) replaces its jar.
    $new=$old.".youtube.com\tTRUE\t/\tTRUE\t2147483647\t__Secure-1PSIDTS\tFAKE_NEW_ROTATION\n";
    $config->ytDlp=$temp.'/missing-downloader';
    $config->youtubeProxy='socks5://127.0.0.1:1';
    Zero\saveYouTubeCookies($config,$old);
    $api->content=$new;
    $bot->handle(callback(1,'cookies'));
    expect(!$store->query('SELECT key FROM states WHERE user_id=1')->fetchColumn(),'non-admin cannot start cookie import');
    $bot->handle(document(1));
    expect($api->downloads===0&&file_get_contents($config->cookiePath())===$old,'non-admin document cannot replace cookies');
    $bot->handle(document(42));
    expect($api->downloads===0,'admin must explicitly enter cookie import flow');
    $bot->handle(callback(42,'cookies:import'));
    expect($store->query('SELECT key FROM states WHERE user_id=42')->fetchColumn()==='cookie.upload'&&(int)$store->query('SELECT expires FROM states WHERE user_id=42')->fetchColumn()===0,'admin import waits without an expiry');
    $screen=end($api->calls)[1];
    expect(end($api->calls)[0]==='sendMessage'&&!isset($screen['reply_markup']),'import uses an editable prompt while the service reply keyboard remains visible');
    expect(!str_contains($screen['text'],'10 دقیقه')&&!str_contains($screen['text'],'/cancel')&&!str_contains($screen['text'],'youtube-cookies.txt'),'import instructions have no deadline, cancel hint or required filename');
    $bot->handle(document(42,'export.rar'));
    $bot->handle(document(42,'export.txt',1048577));
    expect($api->downloads===0,'wrong extension and oversized documents rejected before fetching');
    $api->content='NOT_A_COOKIE_EXPORT_WITH_PRIVATE_DATA';
    $bot->handle(document(42));
    expect(file_get_contents($config->cookiePath())===$old,'malformed upload preserves previous valid cookie file');
    expect(!str_contains(json_encode($api->calls),'NOT_A_COOKIE_EXPORT_WITH_PRIVATE_DATA'),'invalid content never appears in replies');
    $api->content=$new; $api->failDownload=true;
    $bot->handle(document(42));
    expect(file_get_contents($config->cookiePath())===$old,'transport failure preserves previous cookies');
    $api->failDownload=false;
    $api->content=str_replace('2147483647','1',$new).".youtube.com\tTRUE\t/\tTRUE\t0\tYSC\tFAKE_GUEST\n";
    $bot->handle(document(42));
    $edits=array_values(array_filter($api->calls,fn($call)=>$call[0]==='editMessageText'));
    expect(file_get_contents($config->cookiePath())===$old&&end($edits)[1]['text']===$bot->text('cookie_upload_expired'),
        'an export with expired sign-in cookies and a fresh guest cookie leaves the saved jar intact');
    $api->content=$new;
    $before=count($api->calls); $bot->handle(document(42,'my-export-2026.TXT'));
    expect(file_get_contents($config->cookiePath())===$new,'valid Telegram document replaces the stored cookie even without a downloader or working proxy');
    $updates=array_slice($api->calls,$before);
    $edits=array_values(array_filter($updates,fn($call)=>$call[0]==='editMessageText'));
    expect(count($edits)===1&&str_contains($edits[0][1]['text'],$bot->ui->plain('cookie_check_youtube_structure'))
        &&!array_filter($updates,fn($call)=>$call[0]==='sendMessage'),'the result edits the original panel and explains how to test the saved cookie');
    expect((fileperms($config->cookiePath())&0077)===0,'replacement cookie file is private');
    expect($store->query('SELECT key FROM states WHERE user_id=42')->fetchColumn()==='cookie.upload','successful import keeps the upload open so more exports can follow');
    expect(count(array_filter($api->calls,fn($c)=>$c[0]==='deleteMessage'))>0,'uploaded cookie message deletion is attempted');
    $bot->handle(callback(42,'cookies:import'));
    $store->query('UPDATE states SET expires=1 WHERE user_id=42');
    $api->content=$old;
    $bot=new Zero\Bot($config,new Zero\Store($temp),$api);
    $bot->handle(document(42));
    expect(file_get_contents($config->cookiePath())===$old,'waiting for a cookie survives a long delay and a process restart');
    $bot->handle(callback(42,'cookies:import'));
    $bot->handle(callback(42,'admin'));
    expect(end($api->calls)[0]==='sendMessage'&&isset(end($api->calls)[1]['reply_markup']['keyboard'])&&!$store->query('SELECT key FROM states WHERE user_id=42')->fetchColumn(),'Back cancels import and restores the reply administration keyboard');
    $bot->handle(callback(42,'cookies:import')); $count=$api->downloads;
    $bot->handle(['message'=>['from'=>['id'=>42],'chat'=>['id'=>42,'type'=>'private'],'text'=>'/cancel']]);
    $bot->handle(document(42));
    expect($api->downloads===$count,'cancel prevents subsequent upload from being imported');
    $store->set('enabled','0');
    $bot->handle(callback(42,'cookies:import'));
    $api->content=$new; $api->failDelete=true;
    $bot->handle(document(42));
    expect(file_get_contents($config->cookiePath())===$new,'admin import works during maintenance and tolerates message deletion failure');
    expect(str_contains((string)end($api->calls)[1]['text'],'حذف خودکار'),'administrator warned when message deletion fails');
    $api->failDelete=false;
    $bot->handle(callback(42,'cookies:import'));
    $api->reportedSize=1048577;
    $count=$api->downloads;
    $bot->handle(document(42));
    expect($api->downloads===$count&&file_get_contents($config->cookiePath())===$new,'getFile metadata size cannot bypass the import limit');
    $api->reportedSize=null; $api->content=$old;
    $bot->handle(callback(42,'cookies:import')); $api->missingPanel=true; $before=count($api->calls);
    $bot->handle(document(42,'deleted-panel.txt'));
    $replacement=(int)$store->get('cookie_menu.42');
    expect($replacement>1000&&file_get_contents($config->cookiePath())===$old,'a deleted persistent import panel is recreated and the cookie is saved');
    expect(count(array_filter(array_slice($api->calls,$before),fn($call)=>$call[0]==='sendMessage'))===1,'only one replacement panel is created after a missing-message error');
    $bot->handle(document(42,'next-cookie.txt'));
    $edits=array_values(array_filter(array_slice($api->calls,$before),fn($call)=>$call[0]==='editMessageText'));
    expect(end($edits)[1]['message_id']===$replacement,'subsequent cookie notices edit the saved replacement message');
    expect(glob($temp.'/.cookies-import-*')===[],'atomic import leaves no temporary cookie exports');
    expect(glob($temp.'/.cookie-check-*')===[],'import never creates a live probe directory');
} finally { Zero\Download::clean($temp); }
