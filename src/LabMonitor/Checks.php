<?php
declare(strict_types=1);

namespace Cowprod\DevMcp\LabMonitor;

use InvalidArgumentException;
use PDO;

/** Tests declared on the equipment records: ping, port or web address. */
final class Checks
{
    public const SECONDS=['1m'=>60,'5m'=>300,'15m'=>900,'1h'=>3600];
    private const PARALLEL=32;
    private const BODY_BYTES=1048576;
    /** One lost packet is not an outage: the second failure in a row counts. */
    private const FAILURES=2;

    public static function validate(array $check): void
    {
        $target=$check['CH_TARGET'];
        if ($check['CH_KIND']==='http') {
            $url=filter_var($target,FILTER_VALIDATE_URL)?parse_url($target):false;
            if ($url===false || !in_array(strtolower($url['scheme']??''),['http','https'],true) || isset($url['user']) || isset($url['pass']))
                throw new InvalidArgumentException('Adresse HTTP ou HTTPS complète et sans identifiants requise, par exemple https://exemple.fr/.');
            self::validateHost(trim($url['host']??'','[]'));
            if ($check['N_PORT']!==null)
                throw new InvalidArgumentException('Le port d’un test URL s’écrit dans l’adresse.');
            if ($check['CH_STATUS']!==null && !preg_match('/^[1-5]\d\d$/D',$check['CH_STATUS']))
                throw new InvalidArgumentException('Code HTTP attendu invalide.');
            return;
        }
        self::validateHost($target);
        if (($check['CH_KIND']==='tcp')!==($check['N_PORT']!==null))
            throw new InvalidArgumentException($check['CH_KIND']==='tcp'?'Indique le port à tester.':'Un ping n’a pas de port. Choisis le test de port.');
        if ($check['CH_STATUS']!==null || $check['CH_CONTENT']!==null)
            throw new InvalidArgumentException('Le code et le texte attendus concernent seulement les tests URL.');
    }

    /** The server must not test itself: its local services trust local calls. */
    private static function validateHost(string $host): void
    {
        $ip=filter_var($host,FILTER_VALIDATE_IP);
        if ($ip!==false) {
            $packed=inet_pton($host);
            if (str_starts_with($packed,str_repeat("\0",10)."\xff\xff"))
                $packed=substr($packed,12);
            $local=strlen($packed)===4
                ? in_array(ord($packed[0]),[0,127],true) || str_starts_with($packed,"\xa9\xfe")
                : str_starts_with($packed,str_repeat("\0",12)) || (ord($packed[0])===0xfe && (ord($packed[1])&0xc0)===0x80);
        } else {
            if (strlen($host)>253 || !preg_match('/^[A-Za-z0-9_](?:[A-Za-z0-9_.-]*[A-Za-z0-9])?$/D',$host)
                // Short or hexadecimal writings of an IP address.
                || preg_match('/(?:^|\.)(?:\d+|0x[0-9a-f]*)$/Di',$host))
                throw new InvalidArgumentException('Adresse IP ou nom de machine invalide.');
            $local=(bool)preg_match('/(?:^|\.)localhost$/Di',$host);
        }
        if ($local)
            throw new InvalidArgumentException('Cette adresse désigne le serveur de surveillance lui-même.');
    }

    private static function signature(array $check): string
    {
        return md5(json_encode(array_map(static fn(string $field): mixed=>$check['CHK_'.$field],
            ['CH_KIND','CH_TARGET','N_PORT','CH_STATUS','CH_CONTENT','CH_TLS']),JSON_THROW_ON_ERROR));
    }

    /** Address without the parameters, which may hold a token. */
    private static function shown(array $check): string
    {
        return $check['CHK_CH_KIND']==='http'?preg_split('/[?#]/',$check['CHK_CH_TARGET'],2)[0]
            :$check['CHK_CH_TARGET'].($check['CHK_N_PORT']===null?'':':'.$check['CHK_N_PORT']);
    }

    private static function paused(?array $equipment): bool
    {
        return $equipment===null || !in_array($equipment['EQU_CH_DISPOSITION'],['in_service','unknown'],true);
    }

    private static function states(PDO $telemetry): array
    {
        return array_column($telemetry->query('SELECT CKS_N_CHK_ID,CKS_CH_SIGNATURE,CKS_DT_CHECK,CKS_DT_SINCE,CKS_N_FAILURES,
            CKS_N_LATENCY,CKS_CH_DETAIL,CKS_DT_CERTIFICATE FROM T_CHECKSTATE')->fetchAll(PDO::FETCH_ASSOC),null,'CKS_N_CHK_ID');
    }

    /** Every test with its latest result, by equipment. */
    public static function byEquipment(PDO $business,PDO $telemetry,array $equipment,int $now): array
    {
        $checks=Inventory::rows($business,'check');
        $states=$checks===[]?[]:self::states($telemetry);
        $found=[];
        foreach ($checks as $id=>$check) {
            $state=$states[$id]??null;
            $seconds=self::SECONDS[$check['CHK_CH_INTERVAL']]??60;
            if ($state!==null && ($state['CKS_CH_SIGNATURE']!==self::signature($check)
                || $now-strtotime($state['CKS_DT_CHECK'].' UTC')>3*$seconds+120))
                $state=null;
            $paused=self::paused($equipment[$check['CHK_N_EQU_ID']]??null);
            $found[$check['CHK_N_EQU_ID']][]=['check'=>$id,'name'=>$check['CHK_CH_NAME'],'kind'=>$check['CHK_CH_KIND'],
                'target'=>self::shown($check),'interval'=>$seconds,
                'status'=>match (true) {
                    $paused=>'paused',$state===null=>'waiting',(int)$state['CKS_N_FAILURES']===0=>'ok',
                    (int)$state['CKS_N_FAILURES']<self::FAILURES=>'failing',default=>'down',
                },
                'at'=>$state['CKS_DT_CHECK']??null,'since'=>$state['CKS_DT_SINCE']??null,
                'latency'=>isset($state['CKS_N_LATENCY'])?(int)$state['CKS_N_LATENCY']:null,
                'detail'=>$state['CKS_CH_DETAIL']??null,'certificate'=>$state['CKS_DT_CERTIFICATE']??null];
        }
        return $found;
    }

    /** State of a machine known only by its tests. */
    public static function state(array $checks): string
    {
        $status=array_column($checks,'status');
        return match (true) {
            in_array('ok',$status,true),in_array('failing',$status,true)=>'En ligne',
            in_array('down',$status,true)=>'Hors ligne',
            in_array('waiting',$status,true)=>'Inconnu',
            default=>'Non supervisé',
        };
    }

    /** [amount, items] for the alert rules. */
    public static function reading(string $operator,array $checks,float $threshold,int $now): array
    {
        if ($operator==='check_down') {
            $down=array_values(array_filter($checks,static fn(array $check): bool=>$check['status']==='down'));
            return [(float)count($down),array_map(static fn(array $check): string=>$check['name'].' ('.$check['detail'].')',$down)];
        }
        $least=INF;
        $items=[];
        foreach ($checks as $check) {
            if ($check['certificate']===null || $check['status']==='paused')
                continue;
            $expires=strtotime($check['certificate'].' UTC');
            $days=floor(($expires-$now)/86400);
            $least=min($least,$days);
            if ($days<$threshold)
                $items[]=$check['name'].' (le '.gmdate('d/m',$expires).')';
        }
        return [is_infinite($least)?9999.0:$least,$items];
    }

    /** Run the tests whose time has come. */
    public static function run(array $config): int
    {
        $business=Inventory::connection($config,'service:lab-monitor-check');
        $equipment=Inventory::rows($business,'equipment');
        $checks=array_filter(Inventory::rows($business,'check'),static fn(array $check): bool=>
            !self::paused($equipment[$check['CHK_N_EQU_ID']]??null));
        if ($checks===[])
            return 0;
        $telemetry=Store::connect($config,'telemetry_write');
        $states=self::states($telemetry);
        $now=time();
        foreach ($checks as $id=>$check) {
            $state=$states[$id]??null;
            if ($state===null || $state['CKS_CH_SIGNATURE']!==self::signature($check)) {
                unset($states[$id]);
                continue;
            }
            // A first failure is confirmed soon, whatever the usual pace.
            $wait=(int)$state['CKS_N_FAILURES']===1?15:self::SECONDS[$check['CHK_CH_INTERVAL']]??60;
            if ($now-strtotime($state['CKS_DT_CHECK'].' UTC')<$wait-5)
                unset($checks[$id]);
        }
        $save=$telemetry->prepare('INSERT INTO T_CHECKSTATE (CKS_N_CHK_ID,CKS_CH_SIGNATURE,CKS_DT_CHECK,CKS_DT_SINCE,CKS_N_FAILURES,
                CKS_N_LATENCY,CKS_CH_DETAIL,CKS_DT_CERTIFICATE) VALUES (?,?,?,?,?,?,?,?)
            ON DUPLICATE KEY UPDATE CKS_CH_SIGNATURE=VALUES(CKS_CH_SIGNATURE),CKS_DT_CHECK=VALUES(CKS_DT_CHECK),CKS_DT_SINCE=VALUES(CKS_DT_SINCE),
                CKS_N_FAILURES=VALUES(CKS_N_FAILURES),CKS_N_LATENCY=VALUES(CKS_N_LATENCY),CKS_CH_DETAIL=VALUES(CKS_CH_DETAIL),
                CKS_DT_CERTIFICATE=VALUES(CKS_DT_CERTIFICATE)');
        foreach (array_chunk($checks,self::PARALLEL,true) as $batch)
            foreach (self::probe($batch) as $id=>$result) {
                $state=$states[$id]??null;
                $at=gmdate('Y-m-d H:i:s');
                $failed=(int)($state['CKS_N_FAILURES']??0);
                $save->execute([$id,self::signature($batch[$id]),$at,
                    $state===null || ($failed===0)!==$result['ok']?$at:$state['CKS_DT_SINCE'],
                    $result['ok']?0:min($failed+1,1000000),$result['latency'],mb_substr($result['detail'],0,255),$result['certificate']]);
            }
        return count($checks);
    }

    /** Test a batch at once: [id => ok, latency, detail, certificate]. */
    public static function probe(array $batch): array
    {
        $results=$pings=$calls=$bodies=[];
        $multi=curl_multi_init();
        foreach ($batch as $id=>$check) {
            if ($check['CHK_CH_KIND']==='ping') {
                // An argument list, without a shell.
                $process=proc_open(['ping','-n','-q','-c','3','-i','0.3','-W','2','--',$check['CHK_CH_TARGET']],
                    [['file','/dev/null','r'],['pipe','w'],['file','/dev/null','w']],$pipes,null,['LC_ALL'=>'C','PATH'=>'/usr/bin:/bin']);
                if ($process===false)
                    $results[$id]=self::result(false,'ping indisponible');
                else
                    $pings[$id]=[$process,$pipes[1]];
                continue;
            }
            $http=$check['CHK_CH_KIND']==='http';
            $host=$check['CHK_CH_TARGET'];
            if (!$http && str_contains($host,':'))
                $host='['.$host.']';
            $call=curl_init($http?$check['CHK_CH_TARGET']:'http://'.$host.':'.$check['CHK_N_PORT']);
            $verify=$check['CHK_CH_TLS']!=='ignore';
            $bodies[$id]='';
            curl_setopt_array($call,[CURLOPT_CONNECTTIMEOUT=>6,CURLOPT_TIMEOUT=>12,CURLOPT_NOSIGNAL=>true,CURLOPT_PROXY=>'',
                CURLOPT_PROTOCOLS_STR=>'http,https',CURLOPT_FOLLOWLOCATION=>false,CURLOPT_FRESH_CONNECT=>true]);
            if ($http) {
                $wanted=$check['CHK_CH_CONTENT']!==null;
                curl_setopt_array($call,[CURLOPT_USERAGENT=>'Mozilla/5.0 (compatible; LabMonitor)',CURLOPT_ENCODING=>'',CURLOPT_CERTINFO=>true,
                    CURLOPT_SSL_VERIFYPEER=>$verify,CURLOPT_SSL_VERIFYHOST=>$verify?2:0,
                    // Without an expected text the headers are enough: stop at the first bytes.
                    CURLOPT_WRITEFUNCTION=>static function ($call,string $part) use (&$bodies,$id,$wanted): int {
                        if (!$wanted || strlen($bodies[$id])>=self::BODY_BYTES)
                            return 0;
                        $bodies[$id].=$part;
                        return strlen($part);
                    }]);
            } else
                curl_setopt($call,CURLOPT_CONNECT_ONLY,true);
            curl_multi_add_handle($multi,$call);
            $calls[$id]=$call;
        }
        $errors=[];
        do {
            curl_multi_exec($multi,$running);
            while ($done=curl_multi_info_read($multi))
                $errors[spl_object_id($done['handle'])]=$done['result'];
            if ($running)
                curl_multi_select($multi,0.5);
        } while ($running);
        foreach ($calls as $id=>$call) {
            $results[$id]=self::answer($batch[$id],$call,$errors[spl_object_id($call)]??CURLE_OK,$bodies[$id]);
            curl_multi_remove_handle($multi,$call);
        }
        foreach ($pings as $id=>[$process,$pipe]) {
            $output=(string)stream_get_contents($pipe);
            fclose($pipe);
            $code=proc_close($process);
            $results[$id]=self::pinged($code,$output);
        }
        return $results;
    }

    private static function result(bool $ok,string $detail,?float $latency=null,?string $certificate=null): array
    {
        return ['ok'=>$ok,'detail'=>$detail,'latency'=>$latency===null?null:(int)round($latency),'certificate'=>$certificate];
    }

    public static function pinged(int $code,string $output): array
    {
        if ($code===0 && preg_match('~= [\d.]+/([\d.]+)/~',$output,$time))
            return self::result(true,'répond',(float)$time[1]);
        return self::result(false,$code===2?'nom introuvable ou réseau inaccessible':'pas de réponse');
    }

    private static function answer(array $check,\CurlHandle $call,int $error,string $body): array
    {
        $http=$check['CHK_CH_KIND']==='http';
        $code=(int)curl_getinfo($call,CURLINFO_RESPONSE_CODE);
        // We stop the reading ourselves once the headers are there.
        if ($error!==CURLE_OK && !($http && $error===CURLE_WRITE_ERROR && $code>0))
            return self::result(false,match ($error) {
                CURLE_COULDNT_RESOLVE_HOST=>'nom introuvable',
                CURLE_COULDNT_CONNECT=>'connexion refusée ou impossible',
                CURLE_OPERATION_TIMEDOUT=>'pas de réponse à temps',
                CURLE_SSL_PEER_CERTIFICATE,CURLE_SSL_CACERT=>'certificat refusé',
                default=>curl_strerror($error)??'erreur '.$error,
            });
        if (!$http)
            return self::result(true,'port ouvert',1000*curl_getinfo($call,CURLINFO_CONNECT_TIME));
        $latency=1000*curl_getinfo($call,CURLINFO_STARTTRANSFER_TIME);
        $expires=strtotime(curl_getinfo($call,CURLINFO_CERTINFO)[0]['Expire date']??'');
        $certificate=$expires===false?null:gmdate('Y-m-d H:i:s',$expires);
        $expected=$check['CHK_CH_STATUS'];
        if ($expected===null?$code<200||$code>=400:$code!==(int)$expected)
            return self::result(false,'code '.$code,$latency,$certificate);
        if ($check['CHK_CH_CONTENT']!==null && !str_contains($body,$check['CHK_CH_CONTENT']))
            return self::result(false,'texte attendu absent',$latency,$certificate);
        return self::result(true,'code '.$code,$latency,$certificate);
    }
}
