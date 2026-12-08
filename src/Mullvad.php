<?php
declare(strict_types=1);
namespace Zero;

final class Mullvad
{
    public const RELAY='/^[a-z]{2}-[a-z0-9]{2,8}-wg-[0-9]{1,4}$/D';
    public const PROFILE='/^[a-f0-9]{16}$/D';
    public const ROUTE='/^[a-f0-9]{16}\.[a-z]{2}-[a-z0-9]{2,8}-wg-[0-9]{1,4}$/D';
    public const MAX_ARCHIVE=2097152, MAX_ROUTES=8;

    public static function routes(Store $store): array
    {
        $routes=json_decode($store->get('mullvad.routes.youtube','[]'),true);
        return is_array($routes)?array_values(array_unique(array_filter($routes,fn($route)=>is_string($route)&&preg_match(self::ROUTE,$route)))):[];
    }

    public static function routeFor(Store $store,int $job): string
    {
        $routes=self::routes($store);
        if($routes) return $routes[max(0,$job)%count($routes)];
        // An older installation must explicitly re-import its device before using its old route again.
        return $store->get('mullvad.route.youtube','off');
    }

    public static function applyYoutube(Config $config,string $route): void
    {
        if($route==='off') return;
        if(!preg_match(self::ROUTE,$route)) throw new MediaFailure('network','Invalid or legacy Mullvad route');
        $config->mullvadRelay=$route;
        $config->youtubeProxy='http://'.$route.':route@mullvad:8181';
        // The separate challenge provider connects from a different network.
        $config->youtubePotUrl='';
    }

    public static function request(string $path,?string $body=null): ?array
    {
        $socket='/run/ciro-mullvad-control/api.sock';
        if(!function_exists('curl_init')||!defined('CURLOPT_UNIX_SOCKET_PATH')||!file_exists($socket)) return null;
        $data=''; $handle=curl_init('http://localhost'.$path);
        $options=[CURLOPT_UNIX_SOCKET_PATH=>$socket,CURLOPT_PROXY=>'',CURLOPT_PROTOCOLS=>CURLPROTO_HTTP,CURLOPT_FOLLOWLOCATION=>false,
            CURLOPT_CONNECTTIMEOUT=>2,CURLOPT_TIMEOUT=>14,CURLOPT_WRITEFUNCTION=>static function($ch,string $chunk) use(&$data): int {
                if(strlen($data)+strlen($chunk)>524288) return 0;
                $data.=$chunk;
                return strlen($chunk);
            }];
        if($body!==null) $options+=[CURLOPT_POST=>true,CURLOPT_POSTFIELDS=>$body,CURLOPT_HTTPHEADER=>['Content-Type: application/octet-stream','Expect:']];
        curl_setopt_array($handle,$options);
        $ok=curl_exec($handle); $status=curl_getinfo($handle,CURLINFO_RESPONSE_CODE); curl_close($handle);
        if($ok===false||$status!==200) return null;
        $decoded=json_decode($data,true);
        return is_array($decoded)?$decoded:null;
    }
}
