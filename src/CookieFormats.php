<?php
declare(strict_types=1);
namespace Zero;

/**
 * Turns the exports that browsers and extensions actually produce into the
 * Netscape text every downloader reads: a Netscape file (with or without its
 * first line), a JSON list of cookies (Cookie-Editor, EditThisCookie) or a
 * "name=value; name=value" header string. Phones usually offer only the last two.
 * The result is validated afterwards by the service's own rules, so a
 * converted export can never be used for another site.
 */
final class CookieFormats
{
    public const MAX_COOKIES=2000;
    /** Telegram formatting is normally separate from the text, but some pastes contain the literal fence. */
    public static function unfence(string $text): string
    {
        $text=preg_replace('/^\xEF\xBB\xBF/','',$text)??$text;
        $text=str_replace(["\r\n","\r"],"\n",$text);
        return preg_replace('/\A[ \t]*```(?:text|txt|plaintext|netscape)?[ \t]*\n(.*)\n[ \t]*```[ \t]*(?:\n)?\z/is','$1',$text)??$text;
    }

    public static function startsNetscapeRow(string $text): bool
    {
        return preg_match('/^(?:#HttpOnly_)?\.?[a-z0-9.-]+[ \t]+(?:TRUE|FALSE)[ \t]+\//iD',$text)===1;
    }

    public static function isNetscapePaste(string $text): bool
    {
        $text=ltrim(self::unfence($text));
        if(preg_match('/^(?:```(?:text|txt|plaintext|netscape)?[ \t]*\n)?# (?:Netscape )?HTTP Cookie File/i',$text)) return true;
        foreach(explode("\n",$text) as $line) if(self::startsNetscapeRow($line)) return true;
        return false;
    }

    /** A pasted message is only treated as cookies when it plausibly is one. */
    public static function looksLikeCookies(string $text): bool
    {
        $text=trim(self::unfence($text));
        if(strlen($text)<24||strlen($text)>CookiePool::MAX_BYTES) return false;
        if(str_starts_with($text,'[')||str_starts_with($text,'{')||str_starts_with($text,'# Netscape')||str_starts_with($text,'# HTTP Cookie File')) return true;
        if(self::isNetscapePaste($text)) return true;
        return preg_match('/^[^\s=;]+=[^;\n]*(?:;\s*[^\s=;]+=[^;\n]*)+$/D',$text)===1;
    }
    /**
     * The complete cookie objects found in text that may have lost its beginning or its end (one part of a long paste).
     * @return list<array<string,mixed>>
     */
    public static function salvage(string $text): array
    {
        $found=[]; $length=strlen($text);
        for($i=0;$i<$length&&count($found)<self::MAX_COOKIES;$i++) {
            if($text[$i]!=='{') continue;
            $depth=0; $string=false; $escape=false;
            for($j=$i;$j<$length;$j++) {
                $c=$text[$j];
                if($string) { if($escape) $escape=false; elseif($c==='\\') $escape=true; elseif($c==='"') $string=false; continue; }
                if($c==='"') $string=true; elseif($c==='{') $depth++; elseif($c==='}' && --$depth===0) {
                    $object=json_decode(substr($text,$i,$j-$i+1),true);
                    if(is_array($object)&&isset($object['name'],$object['domain'])&&is_string($object['name'])&&is_string($object['domain'])) { $found[]=$object; $i=$j; }
                    break;
                }
            }
        }
        return $found;
    }
    /** @throws \RuntimeException when the text is none of the supported formats */
    public static function toNetscape(string $content,string $domain=''): string
    {
        $content=trim(self::unfence($content),"\n\r");
        $first=ltrim($content);
        if($first==='') throw new \RuntimeException('Unrecognized cookie format');
        if($first[0]==='['||$first[0]==='{') return self::fromJson($first);
        if(self::isNetscapePaste($content)||str_starts_with($first,'#')) return self::fromNetscape($content."\n");
        return self::fromHeader($content,$domain);
    }
    private static function fromNetscape(string $content): string
    {
        // Some mobile clients replace column tabs with spaces. Split only the six
        // separators, leaving the last field (which is opaque) untouched.
        $lines=explode("\n",$content);
        foreach($lines as &$line) {
            if(!str_contains($line,"\t")&&preg_match('~^((?:#HttpOnly_)?\.?[a-z0-9.-]+) +(TRUE|FALSE) +(/[^ ]*) +(TRUE|FALSE) +([0-9]+) +([^ ]+) +(.*)$~iD',$line,$fields)) {
                $fields[2]=strtoupper($fields[2]); $fields[4]=strtoupper($fields[4]);
                $line=implode("\t",array_slice($fields,1));
            }
            $httpOnly=str_starts_with($line,'#HttpOnly_');
            if(!$httpOnly&&str_starts_with($line,'#')) continue;
            $fields=explode("\t",$line);
            if(count($fields)!==7||!in_array($fields[1],['TRUE','FALSE'],true)) continue;
            $domain=$httpOnly?substr($fields[0],10):$fields[0];
            $fields[0]=($httpOnly?'#HttpOnly_':'').self::netscapeDomain($domain,$fields[1]==='TRUE');
            if($fields[4]==='') $fields[4]='0';
            $line=implode("\t",$fields);
        }
        unset($line);
        $content=implode("\n",$lines);
        // Some tools omit the first line that downloaders require.
        if(!preg_match('/^# (?:Netscape )?HTTP Cookie File/',$content)) $content="# Netscape HTTP Cookie File\n".$content;
        return $content;
    }
    // The Netscape reader requires the subdomain flag and leading dot to agree.
    private static function netscapeDomain(string $domain,bool $includeSubdomains): string
    {
        return ($includeSubdomains?'.':'').ltrim($domain,'.');
    }

    private static function row(string $domain,bool $includeSubdomains,string $path,bool $secure,int $expires,string $name,string $value,bool $httpOnly): string
    {
        foreach([$domain,$path,$name,$value] as $field) if(preg_match('/[\x00-\x08\x0A-\x1F\x7F\t]/',$field)) throw new \RuntimeException('Invalid cookie field');
        if($domain===''||$name==='') throw new \RuntimeException('Invalid cookie field');
        return ($httpOnly?'#HttpOnly_':'').self::netscapeDomain($domain,$includeSubdomains)."\t".($includeSubdomains?'TRUE':'FALSE')."\t".($path!==''?$path:'/')."\t".($secure?'TRUE':'FALSE')."\t".max(0,$expires)."\t".$name."\t".$value;
    }
    private static function fromJson(string $content): string
    {
        try { $data=json_decode($content,true,16,JSON_THROW_ON_ERROR); }
        catch(\JsonException) { throw new \RuntimeException('Invalid cookie JSON'); }
        // Some extensions wrap the list: {"cookies":[...]}.
        if(is_array($data)&&isset($data['cookies'])&&is_array($data['cookies'])) $data=$data['cookies'];
        if(!is_array($data)||!array_is_list($data)||!$data||count($data)>self::MAX_COOKIES) throw new \RuntimeException('Invalid cookie JSON');
        $rows=["# Netscape HTTP Cookie File"];
        foreach($data as $cookie) {
            if(!is_array($cookie)||!isset($cookie['name'],$cookie['domain'])||!is_string($cookie['name'])||!is_string($cookie['domain'])||!(is_string($cookie['value']??'')||is_int($cookie['value']??0))) throw new \RuntimeException('Invalid cookie JSON');
            $domain=strtolower($cookie['domain']);
            // A host-only cookie has no leading dot and does not cover subdomains.
            $hostOnly=array_key_exists('hostOnly',$cookie)?(bool)$cookie['hostOnly']:!str_starts_with($domain,'.');
            $expires=0;
            foreach(['expirationDate','expires','expiry','expiration'] as $name) if(isset($cookie[$name])&&is_numeric($cookie[$name])) { $expires=(int)floor((float)$cookie[$name]); break; }
            if(!empty($cookie['session'])) $expires=0;
            $rows[]=self::row($domain,!$hostOnly,(string)($cookie['path']??'/'),!empty($cookie['secure']),$expires,$cookie['name'],(string)($cookie['value']??''),!empty($cookie['httpOnly']));
        }
        return implode("\n",$rows)."\n";
    }
    private static function fromHeader(string $content,string $domain): string
    {
        $line=trim($content);
        if($domain===''||str_contains($line,"\n")||!preg_match('/^[^\s=;]+=[^;]*(?:;\s*[^\s=;]+=[^;]*)*;?$/D',$line)) throw new \RuntimeException('Unrecognized cookie format');
        $rows=["# Netscape HTTP Cookie File"]; $count=0;
        foreach(explode(';',$line) as $pair) {
            $pair=trim($pair); if($pair==='') continue;
            [$name,$value]=explode('=',$pair,2);
            // A header string carries no domain, path or lifetime; treat it as a session cookie of the site.
            $rows[]=self::row('.'.$domain,true,'/',true,0,$name,$value,false);
            if(++$count>self::MAX_COOKIES) throw new \RuntimeException('Too many cookies');
        }
        return implode("\n",$rows)."\n";
    }
}
