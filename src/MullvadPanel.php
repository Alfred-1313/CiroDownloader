<?php
declare(strict_types=1);
namespace Zero;
require_once __DIR__.'/Mullvad.php';

final class MullvadPanel
{
    private const PAGE=8, RESULT_PAGE=55;
    public function __construct(private Bot $bot,private Personalization $editor) {}

    private function views(int $chat): array
    {
        return json_decode($this->bot->store->get('mullvad.views.'.$chat,'{}'),true)?:[];
    }

    private function view(int $chat,int $message): array
    {
        return $this->views($chat)[$message]??[];
    }

    /** @param list<list<array{0:string,1:array,2?:array,3?:string}>> $buttons */
    private function show(int $chat,int $message,string $text,array $buttons,array $context): int
    {
        $token=bin2hex(random_bytes(5)); $actions=[]; $keyboard=[];
        foreach($buttons as $row) {
            $rendered=[];
            foreach($row as [$key,$action,$values,$colour]) {
                $button=$this->bot->ui->button($key,'custom:wg:'.$token.':'.count($actions),$values??[]);
                $actions[]=$action;
                if($colour!==null) { $button['style']=$colour; $button['_preview']=true; }
                $rendered[]=$button;
            }
            $keyboard[]=$rendered;
        }
        $id=$this->editor->send($chat,$text,$keyboard,$message);
        $views=$this->views($chat); unset($views[$message],$views[$id]);
        $views[$id]=['token'=>$token,'actions'=>$actions,'context'=>$context,'expires'=>time()+1800];
        $this->bot->store->set('mullvad.views.'.$chat,json_encode(array_slice($views,-8,null,true),JSON_THROW_ON_ERROR));
        return $id;
    }

    private function button(string $key,array $action,array $values=[],?string $colour=null): array
    {
        return [$key,$action,$values,$colour];
    }

    private function footer(array $back): array { return [$this->button('back',$back),$this->button('close',['close'])]; }

    private function flag(string $code): string
    {
        if(!preg_match('/^[a-z]{2}$/D',$code)) return '🌐';
        return mb_chr(0x1F1E6+ord($code[0])-97,'UTF-8').mb_chr(0x1F1E6+ord($code[1])-97,'UTF-8');
    }

    private function name(array $profile): string
    {
        return mb_substr((string)($profile['name']??'Mullvad'),0,33).' · '.substr((string)$profile['id'],-4);
    }

    private function saveRoutes(array $routes): void
    {
        $s=$this->bot->store;
        $s->db->exec('BEGIN IMMEDIATE');
        try {
            $s->set('mullvad.routes.youtube',json_encode(array_values($routes),JSON_THROW_ON_ERROR));
            $s->query("DELETE FROM settings WHERE key='mullvad.route.youtube'");
            $s->db->exec('COMMIT');
        } catch(\Throwable $e) { $s->db->exec('ROLLBACK'); throw $e; }
    }

    private function home(int $chat,int $message,string $notice=''): void
    {
        $ui=$this->bot->ui; $profiles=Mullvad::request('/profiles'); $routes=Mullvad::routes($this->bot->store);
        $labels=array_map(function(string $route): string { [, $relay]=explode('.',$route,2); return $this->flag(substr($relay,0,2)).' '.$relay; },$routes);
        $rows=[[$this->button('mullvad_import',['import'])]];
        if($profiles) $rows[]=[$this->button('mullvad_search',['search',''])];
        foreach($profiles??[] as $profile) {
            if(!preg_match(Mullvad::PROFILE,(string)($profile['id']??''))) continue;
            $rows[]=[$this->button('mullvad_choice',['countries',$profile['id'],0,''],['label'=>'🗂 '.$this->name($profile)])];
        }
        if($routes||Mullvad::routeFor($this->bot->store,0)!=='off') $rows[]=[$this->button('mullvad_off',['off'])];
        $rows[]=$this->footer(['settings']);
        $text=$ui->text('mullvad_settings',['selected'=>$labels?implode('، ',$labels):$ui->plain('mullvad_off')]);
        if($profiles===null) $notice=$ui->text('mullvad_unavailable');
        elseif(!$profiles&&$notice==='') $notice=$ui->text('mullvad_empty');
        $this->show($chat,$message,$text.($notice!==''?"\n\n".$notice:''),$rows,['screen'=>'home']);
    }

    private function countries(int $chat,int $message,string $profile,int $page,string $query,string $notice=''): void
    {
        $ui=$this->bot->ui; $profiles=Mullvad::request('/profiles')??[]; $choices=[];
        $query=mb_strtolower(trim($query));
        $aliases=['us'=>'us usa america united states امریکا آمریکا ایالات متحده','gb'=>'gb uk england britain united kingdom انگلیس بریتانیا','de'=>'de germany آلمان','fi'=>'fi finland فنلاند','tr'=>'tr turkey türkiye ترکیه','se'=>'se sweden سوئد','nl'=>'nl netherlands هلند','ca'=>'ca canada کانادا'];
        foreach($profiles as $item) {
            $id=(string)($item['id']??'');
            if(!preg_match(Mullvad::PROFILE,$id)||($profile!==''&&$profile!==$id)) continue;
            foreach(Mullvad::request('/relays?profile='.$id)??[] as $node) {
                $code=(string)($node['code']??'');
                if(!preg_match('/^[a-z]{2}$/D',$code)) continue;
                $search=mb_strtolower(implode(' ',[$code,$node['country'],$node['city'],$node['name'],$aliases[$code]??'']));
                if($query!==''&&!str_contains($search,$query)) continue;
                $choices[$code.'.'.$id]=['id'=>$id,'country'=>$node['country'],'code'=>$code,'name'=>$this->name($item)];
            }
        }
        uasort($choices,fn($a,$b)=>[$a['country'],$a['name']]<=>[$b['country'],$b['name']]);
        $page=max(0,min($page,intdiv(max(0,count($choices)-1),self::PAGE)));
        $rows=[[$this->button('mullvad_search',['search',$profile])]];
        foreach(array_slice($choices,$page*self::PAGE,self::PAGE) as $item) {
            $name=$this->flag($item['code']).' '.$item['country'];
            if($profile===''&&count($profiles)>1) $name.=' · '.mb_substr($item['name'],0,28);
            $rows[]=[$this->button('mullvad_choice',['servers',$item['id'],$item['code'],0,$profile,$query],['label'=>$name])];
        }
        $this->pagination($rows,$page,count($choices),fn($p)=>['countries',$profile,$p,$query]);
        if($profile!==''&&$query==='') $rows[]=[$this->button('mullvad_remove',['remove_confirm',$profile])];
        $rows[]=$this->footer($query!==''&&$profile!==''?['countries',$profile,0,'']:['home']);
        $text=$ui->text('mullvad_countries').($query!==''?"\n".$ui->text('mullvad_query',['query'=>$query]):'');
        if($notice!=='') $text.="\n\n".$notice;
        if(!$choices) $text.="\n\n".$ui->text('mullvad_no_locations');
        $this->show($chat,$message,$text,$rows,['screen'=>'countries']);
    }

    private function pagination(array &$rows,int $page,int $total,callable $action): void
    {
        $nav=[];
        if($page>0) $nav[]=$this->button('previous',$action($page-1));
        if(($page+1)*self::PAGE<$total) $nav[]=$this->button('next',$action($page+1));
        if($nav) $rows[]=$nav;
    }

    private function servers(int $chat,int $message,array $screen,array $manual=[],string $notice='',?array $bulk=null): int
    {
        [, $id,$country,$page,$origin,$query]=$screen;
        $ui=$this->bot->ui;
        $nodes=Mullvad::request('/relays?profile='.$id.'&country='.$country)??[];
        if(!$nodes) { $this->home($chat,$message,$ui->text('mullvad_no_locations')); return $message; }
        $bulk??=Mullvad::request('/ping?profile='.$id.'&country='.$country)??[];
        $results=array_replace($bulk['results']??[],array_map(fn($probe)=>$probe['ms'],$manual));
        $selected=Mullvad::routes($this->bot->store);
        $page=max(0,min($page,intdiv(count($nodes)-1,self::PAGE)));
        $screen[3]=$page;
        $resultPages=(int)ceil(count($nodes)/self::RESULT_PAGE);
        $resultPage=max(0,min((int)($screen[6]??0),$resultPages-1));
        $screen[6]=$resultPage;
        $rows=[[$this->button('mullvad_ping_all',['all',...array_slice($screen,1)])]];
        foreach(array_slice($nodes,$page*self::PAGE,self::PAGE) as $node) {
            $server=(string)$node['name']; $route=$id.'.'.$server; $ms=$results[$server]??null;
            $isSelected=in_array($route,$selected,true);
            $time=$ms===null?'':($ms>=0?$ui->plainWith('mullvad_latency',['ms'=>$ms]):$ui->plain('mullvad_no_ping'));
            $rows[]=[
                $this->button('mullvad_choice',['toggle',$server,...array_slice($screen,1)],['label'=>($isSelected?'✅ ':'').$server.' · '.$node['city']]),
                $this->button($time===''?'mullvad_ping':'mullvad_choice',['ping',$server,...array_slice($screen,1)],['label'=>$time],$ms===null?null:($ms>=0?'success':'danger')),
            ];
        }
        $this->pagination($rows,$page,count($nodes),fn($p)=>['servers',$id,$country,$p,$origin,$query,$resultPage]);
        if(isset($bulk['total'])&&$resultPages>1) {
            $nav=[];
            if($resultPage>0) $nav[]=$this->button('mullvad_ping_previous',['servers',$id,$country,$page,$origin,$query,$resultPage-1]);
            if($resultPage+1<$resultPages) $nav[]=$this->button('mullvad_ping_next',['servers',$id,$country,$page,$origin,$query,$resultPage+1]);
            $rows[]=$nav;
        }
        $rows[]=$this->footer(['countries',$origin,0,$query]);
        $text=$ui->text('mullvad_servers',['country'=>$this->flag($country).' '.$nodes[0]['country']]);
        if(isset($bulk['total'])) {
            $text.="\n\n".$ui->text('mullvad_ping_progress',['done'=>count($bulk['results']??[]),'total'=>$bulk['total']]);
            if($resultPages>1) $text.="\n".$ui->text('mullvad_ping_page',['page'=>$resultPage+1,'pages'=>$resultPages]);
            foreach(array_slice($nodes,$resultPage*self::RESULT_PAGE,self::RESULT_PAGE) as $node) {
                $name=(string)$node['name'];
                if(!array_key_exists($name,$results)) continue;
                $ms=$results[$name];
                $delay=$ms>=0?$ui->plainWith('mullvad_latency',['ms'=>$ms]):$ui->plain('mullvad_no_ping');
                $text.="\n".$ui->text('mullvad_ping_line',['name'=>$name,'time'=>$delay]);
            }
        }
        if($notice!=='') $text.="\n\n".$notice;
        return $this->show($chat,$message,$text,$rows,['screen'=>'servers','args'=>$screen,'manual'=>$manual]);
    }

    public function callback(int $chat,int $user,int $message,array $parts): void
    {
        if($chat!==$user||!$this->bot->admin($user)) return;
        if(!isset($parts[2])) { $this->unwatch($chat,$message); $this->home($chat,$message); return; }
        $view=$this->view($chat,$message);
        $action=$view['actions'][$parts[3]??'']??null;
        if(($view['expires']??0)<time()||($view['token']??'')!==$parts[2]||!is_array($action)) return;
        $ui=$this->bot->ui; $s=$this->bot->store; $op=$action[0];
        $s->query('DELETE FROM states WHERE user_id=?',[$user]);
        if(!in_array($op,['servers','toggle','ping','all'],true)) $this->unwatch($chat,$message);
        if($op==='home') $this->home($chat,$message);
        elseif($op==='settings') $this->editor->handle($chat,$user,'custom:settings:youtube',$message);
        elseif($op==='close') $this->editor->handle($chat,$user,'custom:close',$message);
        elseif($op==='off') { $this->saveRoutes([]); $this->home($chat,$message,$ui->text('mullvad_saved')); }
        elseif($op==='countries') $this->countries($chat,$message,$action[1],$action[2],$action[3]);
        elseif(in_array($op,['import','search'],true)) $this->prompt($chat,$message,$op,$action[1]??'');
        elseif($op==='remove_confirm') {
            $this->show($chat,$message,$ui->text('mullvad_remove_confirm'),[[$this->button('mullvad_remove',['remove',$action[1]])],$this->footer(['countries',$action[1],0,''])],['screen'=>'remove']);
        } elseif($op==='remove') {
            $removed=Mullvad::request('/remove?profile='.$action[1],'');
            if($removed) $this->saveRoutes(array_filter(Mullvad::routes($s),fn($route)=>!str_starts_with($route,$action[1].'.')));
            $this->home($chat,$message,$ui->text($removed?'mullvad_removed':'mullvad_unavailable'));
        } else {
            $manual=$view['context']['manual']??[];
            $screen=['servers',...array_slice($action,in_array($op,['ping','toggle'],true)?2:1)];
            [, $id,$country]=$screen;
            $notice=''; $bulk=null;
            if($op==='ping'||$op==='toggle') {
                $name=$action[1]; $route=$id.'.'.$name; $routes=Mullvad::routes($s);
                if($op==='toggle'&&in_array($route,$routes,true)) $this->saveRoutes(array_diff($routes,[$route]));
                elseif($op==='toggle'&&count($routes)>=Mullvad::MAX_ROUTES) $notice=$ui->text('mullvad_route_limit',['limit'=>Mullvad::MAX_ROUTES]);
                elseif($op==='toggle'&&($manual[$name]['at']??0)>=time()-90&&($manual[$name]['ms']??-1)>=0) $this->saveRoutes([...$routes,$route]);
                else {
                    $probe=Mullvad::request('/check?route='.$route);
                    $manual[$name]=['ms'=>is_int($probe['ms']??null)?$probe['ms']:-1,'at'=>time()];
                    if($op==='toggle') {
                        if(($probe['mullvad_exit_ip_hostname']??null)===$name) $this->saveRoutes([...$routes,$route]);
                        else $notice=$ui->text('mullvad_failed');
                    }
                }
            } elseif($op==='all') {
                $bulk=Mullvad::request('/ping?profile='.$id.'&country='.$country,'');
                if(isset($bulk['total'])) $manual=[];
                else $notice=$ui->text(!empty($bulk['busy'])?'mullvad_ping_busy':'mullvad_unavailable');
            }
            $next=$this->servers($chat,$message,$screen,$manual,$notice,$bulk);
            if(isset($bulk['total'])) $s->set('mullvad.watch',json_encode(['chat'=>$chat,'message'=>$next,'count'=>count($bulk['results']??[]),'expires'=>time()+1500],JSON_THROW_ON_ERROR));
        }
    }

    private function prompt(int $chat,int $message,string $op,string $profile,string $notice=''): void
    {
        $id=$this->show($chat,$message,$this->bot->text('mullvad_prompt_'.$op).($notice!==''?"\n\n".$notice:''),
            [$this->footer($profile===''?['home']:['countries',$profile,0,''])],['screen'=>$op,'profile'=>$profile]);
        $token=$this->view($chat,$id)['token'];
        $this->bot->store->query('INSERT OR REPLACE INTO states(user_id,key,expires) VALUES (?,?,?)',[$chat,'mullvad:'.$op.':'.$id.':'.$token,time()+600]);
    }

    public function receive(int $chat,int $user,array $message,string $state): void
    {
        if($chat!==$user||!$this->bot->admin($user)||!preg_match('/^mullvad:(import|search):(\d+):([a-f0-9]{10})$/D',$state,$match)) return;
        [, $op,$id,$token]=$match; $id=(int)$id;
        $view=$this->view($chat,$id);
        if(($view['token']??'')!==$token||($view['context']['screen']??'')!==$op) return;
        $profile=(string)($view['context']['profile']??'');
        if($op==='search') {
            $query=trim((string)($message['text']??''));
            if($query===''||mb_strlen($query)>64) { $this->prompt($chat,$id,$op,$profile,$this->bot->text('mullvad_search_invalid')); return; }
            $this->bot->store->query('DELETE FROM states WHERE user_id=? AND key=?',[$user,$state]);
            $this->countries($chat,$id,$profile,0,$query);
            return;
        }
        try {
            $file=$message['document']??[]; $size=(int)($file['file_size']??0); $name=(string)($file['file_name']??'');
            if(!$this->bot->api instanceof FileApi||!preg_match('/\.zip$/iD',$name)||$size<1||$size>Mullvad::MAX_ARCHIVE||empty($file['file_id'])) throw new \RuntimeException('Expected bounded ZIP');
            $remote=$this->bot->api->call('getFile',['file_id'=>$file['file_id']]);
            $data=$this->bot->api->downloadFile((string)($remote['file_path']??''),Mullvad::MAX_ARCHIVE);
            // Remove the upload from the private chat before committing any device keys.
            if($this->bot->api->call('deleteMessage',['chat_id'=>$chat,'message_id'=>(int)($message['message_id']??0)])!==true) throw new \RuntimeException('Upload deletion not confirmed');
            $imported=Mullvad::request('/import?name='.rawurlencode(mb_substr($name,0,80)),$data);
            if(!preg_match(Mullvad::PROFILE,(string)($imported['id']??''))) throw new \RuntimeException('Import not confirmed');
        } catch(\Throwable) { $this->prompt($chat,$id,$op,'',$this->bot->text('mullvad_import_invalid')); return; }
        $this->bot->store->query('DELETE FROM states WHERE user_id=? AND key=?',[$user,$state]);
        $this->countries($chat,$id,$imported['id'],0,'',$this->bot->text('mullvad_imported',['count'=>$imported['relays']]));
    }

    private function unwatch(int $chat,int $message): void
    {
        $watch=json_decode($this->bot->store->get('mullvad.watch','{}'),true);
        if(($watch['chat']??0)===$chat&&($watch['message']??0)===$message) $this->bot->store->set('mullvad.watch','');
    }

    /** Refresh the existing message while a country-wide ping is running. */
    public function tick(): bool
    {
        $s=$this->bot->store;
        $watch=json_decode($s->get('mullvad.watch','{}'),true);
        if(!$watch) return false;
        $chat=(int)$watch['chat']; $message=(int)$watch['message'];
        $context=$this->view($chat,$message)['context']??[];
        if(($watch['expires']??0)<time()||!$this->bot->admin($chat)||($context['screen']??'')!=='servers') { $s->set('mullvad.watch',''); return false; }
        $args=$context['args'];
        try {
            $bulk=Mullvad::request('/ping?profile='.$args[1].'&country='.$args[2]);
            if(!isset($bulk['total'])) { $s->set('mullvad.watch',''); return false; }
            $count=count($bulk['results']??[]);
            if($count!==$watch['count']) {
                $watch['message']=$this->servers($chat,$message,$args,$context['manual']??[],'',$bulk);
                $watch['count']=$count;
            }
            $active=$count<$bulk['total'];
            $s->set('mullvad.watch',$active?json_encode($watch,JSON_THROW_ON_ERROR):'');
            return $active;
        } catch(\Throwable) { $s->set('mullvad.watch',''); return false; }
    }
}
