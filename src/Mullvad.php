<?php
declare(strict_types=1);
namespace Zero;

final class Mullvad
{
    private const CONTROL='http://mullvad:8181';
    public const RELAY='/^[a-z]{2}-[a-z0-9]{2,8}-wg-[0-9]{1,4}$/D';

    public static function selected(Store $store): string
    {
        return $store->get('mullvad.route.youtube','off');
    }

    public static function applyYoutube(Config $config,Store $store): void
    {
        $relay=self::selected($store);
        if($relay==='off') return;
        if(!preg_match(self::RELAY,$relay)) throw new MediaFailure('network','Invalid saved Mullvad route');
        $proxy='http://'.$relay.':route@mullvad:8181';
        $config->mullvadRelay=$relay;
        $config->youtubeProxy=$proxy;
        // A separate challenge provider connects from a different network, so it cannot share this job's exit IP.
        $config->youtubePotUrl='';
    }

    public static function catalog(): array
    {
        return self::get('/relays',262144,4)??[];
    }

    public static function check(string $relay): bool
    {
        if(!preg_match(self::RELAY,$relay)) return false;
        $result=self::get('/check?relay='.$relay,2048,12);
        return ($result['mullvad_exit_ip']??false)===true&&($result['mullvad_exit_ip_hostname']??null)===$relay;
    }

    private static function get(string $path,int $limit,int $timeout): ?array
    {
        $data=''; $handle=curl_init(self::CONTROL.$path);
        curl_setopt_array($handle,[CURLOPT_PROXY=>'',CURLOPT_PROTOCOLS=>CURLPROTO_HTTP,CURLOPT_FOLLOWLOCATION=>false,
            CURLOPT_CONNECTTIMEOUT=>2,CURLOPT_TIMEOUT=>$timeout,CURLOPT_WRITEFUNCTION=>static function($ch,string $chunk) use(&$data,$limit): int {
                if(strlen($data)+strlen($chunk)>$limit) return 0;
                $data.=$chunk;
                return strlen($chunk);
            }]);
        $ok=curl_exec($handle); $status=curl_getinfo($handle,CURLINFO_RESPONSE_CODE); curl_close($handle);
        if($ok===false||$status!==200) return null;
        $decoded=json_decode($data,true);
        return is_array($decoded)?$decoded:null;
    }
}
