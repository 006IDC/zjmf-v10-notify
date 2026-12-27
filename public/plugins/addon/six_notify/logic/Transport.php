<?php
namespace addon\six_notify\logic;

use InvalidArgumentException;

final class Transport
{
    private const HOSTS = [
        'wecom' => ['qyapi.weixin.qq.com'],
        'feishu' => ['open.feishu.cn'],
        'telegram' => ['api.telegram.org'],
        'dingtalk' => ['oapi.dingtalk.com'],
    ];

    private static $dingTokenCache = [];

    public static function validate(string $kind, array $cfg): void
    {
        if (!in_array($kind, ['wecom','feishu','telegram','dingtalk','webhook'], true)) {
            throw new InvalidArgumentException('不支持的通知渠道');
        }
        if ($kind === 'telegram') {
            if (!preg_match('/^[0-9]{5,20}:[A-Za-z0-9_-]{20,}$/D', (string)($cfg['token'] ?? '')) || !preg_match('/^(@[A-Za-z0-9_]{5,}|-?[0-9]{1,20})$/D', (string)($cfg['chat_id'] ?? ''))) {
                throw new InvalidArgumentException('Telegram 令牌或会话编号格式错误');
            }
            return;
        }
        if ($kind === 'dingtalk' && empty($cfg['url'])) {
            foreach (['app_key','app_secret','conversation_id','robot_code'] as $field) {
                if (!is_string($cfg[$field] ?? null) || trim($cfg[$field]) === '') throw new InvalidArgumentException('钉钉应用机器人配置不完整');
            }
            return;
        }
        $url = (string)($cfg['url'] ?? '');
        $u = parse_url($url);
        if (!$u || ($u['scheme'] ?? '') !== 'https' || empty($u['host']) || isset($u['user']) || isset($u['pass']) || isset($u['fragment']) || isset($u['port'])) {
            throw new InvalidArgumentException('请输入标准 HTTPS 接收地址');
        }
        $host = strtolower($u['host']);
        if (preg_match('/[\x00-\x20\x7f\\\\]/', $url) || !filter_var($host,FILTER_VALIDATE_DOMAIN,FILTER_FLAG_HOSTNAME)
            || !preg_match('/\.[a-z][a-z0-9-]*$/D',$host) || filter_var($host, FILTER_VALIDATE_IP) || $host === 'localhost' || strpos($host, '.') === false) {
            throw new InvalidArgumentException('接收地址须使用公网域名');
        }
        if ($kind !== 'webhook' && !in_array($host, self::HOSTS[$kind], true)) {
            throw new InvalidArgumentException('接收地址与渠道平台不匹配');
        }
        parse_str($u['query']??'', $query);
        if (($kind==='wecom' && (empty($query['key']) || !is_string($query['key']))) ||
            ($kind==='dingtalk' && (empty($query['access_token']) || !is_string($query['access_token'])))) {
            throw new InvalidArgumentException('请填写包含完整密钥的机器人地址');
        }
        $paths = [
            'wecom'=>'~^/cgi-bin/webhook/send$~',
            'feishu'=>'~^/open-apis/bot/v2/hook/[^/]+$~',
            'dingtalk'=>'~^/robot/send$~',
        ];
        if (isset($paths[$kind]) && !preg_match($paths[$kind], $u['path'] ?? '')) {
            throw new InvalidArgumentException('接收地址路径与渠道不匹配');
        }
    }

    public static function buildRequest(string $kind, array $cfg, string $text, string $deliveryId): array
    {
        self::validate($kind, $cfg);
        if ($text === '' || strlen($text) > 4000) throw new InvalidArgumentException('消息内容为空或过长');
        if (!preg_match('/^[A-Za-z0-9_-]{1,100}$/D', $deliveryId)) throw new InvalidArgumentException('投递编号格式错误');
        $url = (string)($cfg['url'] ?? '');
        $payload = [];
        $headers = ['Content-Type: application/json'];
        switch ($kind) {
            case 'wecom': $payload = ['msgtype'=>'text','text'=>['content'=>$text]]; break;
            case 'feishu':
                $payload = ['msg_type'=>'text','content'=>['text'=>$text]];
                if (!empty($cfg['secret'])) {
                    $time = (string)time();
                    $signature = base64_encode(hash_hmac('sha256', '', $time . "\n" . $cfg['secret'], true));
                    $payload['timestamp'] = $time;
                    $payload['sign'] = $signature;
                }
                break;
            case 'dingtalk':
                if (empty($cfg['url'])) {
                    $url = 'https://api.dingtalk.com/v1.0/robot/groupMessages/send';
                    $payload = ['robotCode'=>$cfg['robot_code'],'openConversationId'=>$cfg['conversation_id'],
                        'msgKey'=>'sampleText','msgParam'=>json_encode(['content'=>$text], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)];
                    break;
                }
                $payload = ['msgtype'=>'text','text'=>['content'=>$text]];
                if (!empty($cfg['secret'])) {
                    $time = (string)(time()*1000);
                    $signature = rawurlencode(base64_encode(hash_hmac('sha256', $time . "\n" . $cfg['secret'], true)));
                    $url .= (strpos($url, '?') === false ? '?' : '&') . 'timestamp=' . $time . '&sign=' . $signature;
                }
                break;
            case 'telegram':
                $url = 'https://api.telegram.org/bot' . $cfg['token'] . '/sendMessage';
                $payload = ['chat_id'=>$cfg['chat_id'],'text'=>$text];
                break;
            case 'webhook':
                $payload = ['id'=>$deliveryId,'text'=>$text,'sent_at'=>gmdate('c')];
                if (!empty($cfg['secret'])) {
                    $headers[] = 'X-SixNotify-Signature: sha256=' . hash_hmac('sha256', json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), $cfg['secret']);
                }
                $headers[] = 'X-SixNotify-Delivery: ' . $deliveryId;
                break;
        }
        return [$url, $headers, json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)];
    }

    public static function interpret(string $kind, int $http, string $body): array
    {
        if ($kind === 'dingtalk_app' && $http === 400 && strpos($body, 'unknown.send.result') !== false) return ['status'=>'unknown','message'=>'钉钉发送结果无法确认'];
        if ($kind === 'dingtalk_app' && $http === 400 && (strpos($body, 'too.many.group') !== false || strpos($body, 'send.byToken.tooFast') !== false)) return ['status'=>'retry','message'=>'钉钉发送频率受限'];
        if ($http === 429 || $http >= 500) return ['status'=>'retry','message'=>'接收平台暂时不可用'];
        if ($http < 200 || $http >= 300) return ['status'=>'failed','message'=>'接收平台拒绝请求，HTTP '.$http];
        if ($kind === 'webhook') return ['status'=>'sent','message'=>'接收端已接受'];
        if ($kind === 'dingtalk_app') {
            $j = json_decode($body, true);
            if (!is_array($j)) return ['status'=>'unknown','message'=>'接收结果无法确认'];
            return is_string($j['processQueryKey'] ?? null) && trim($j['processQueryKey']) !== '' ? ['status'=>'sent','message'=>'平台已接受'] : ['status'=>'unknown','message'=>'接收结果无法确认'];
        }
        $json = json_decode($body, true);
        // An incomplete acknowledgement cannot safely be offered for manual replay.
        $unknown = ['status'=>'unknown','message'=>'接收结果无法确认'];
        if (!is_array($json)) return $unknown;
        if ($kind === 'telegram') {
            if (!is_bool($json['ok'] ?? null)) return $unknown;
            $ok = $json['ok'];
            $code = $json['error_code'] ?? null;
        } else {
            $code = $json[$kind === 'feishu' ? 'code' : 'errcode'] ?? null;
            if (!is_int($code)) return $unknown;
            $ok = $code === 0;
        }
        if (!$ok && in_array((string)$code,['45009','9499','429','130101'],true)) {
            return ['status'=>'retry','message'=>'平台限流，稍后重试'];
        }
        $suffix=is_int($code)?'（'.$code.'）':'';
        return ['status'=>$ok ? 'sent' : 'failed','message'=>$ok ? '平台已接受' : '平台返回业务错误'.$suffix];
    }


    private static function publicIp(string $ip): bool
    {
        if (!filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4 | FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE)) return false;
        [$a,$b,$c]=array_map('intval',explode('.',$ip));
        return $a>0 && $a<224 && !($a===100 && $b>=64 && $b<=127)
            && !($a===198 && ($b===18 || $b===19)) && !($a===169 && $b===254)
            && !($a===192 && $b===0 && ($c===0 || $c===2))
            && !($a===198 && $b===51 && $c===100) && !($a===203 && $b===0 && $c===113);
    }

    private static function dingToken(array $cfg): array
    {
        $cacheKey = hash('sha256', $cfg['app_key'] . "\0" . $cfg['app_secret']);
        $cached = self::$dingTokenCache[$cacheKey] ?? null;
        if (!$cached && function_exists('cache')) {
            $stored=cache('six_notify_ding_'.$cacheKey);
            if (is_string($stored) && $stored!=='') {
                try { $cached=Vault::open($stored); } catch (\Throwable $ignored) {}
            }
        }
        if ($cached && $cached['expires'] > time()) return ['status'=>'sent','token'=>$cached['token']];
        $host = 'api.dingtalk.com';
        $ips = gethostbynamel($host);
        if (!$ips) return ['status'=>'retry','message'=>'钉钉服务暂时无法解析'];
        foreach ($ips as $ip) if (!self::publicIp($ip)) return ['status'=>'failed','message'=>'钉钉服务地址异常'];
        $ch = curl_init('https://api.dingtalk.com/v1.0/oauth2/accessToken');
        curl_setopt_array($ch, [CURLOPT_POST=>true,CURLOPT_POSTFIELDS=>json_encode(['appKey'=>$cfg['app_key'],'appSecret'=>$cfg['app_secret']], JSON_THROW_ON_ERROR),
            CURLOPT_HTTPHEADER=>['Content-Type: application/json'],CURLOPT_RETURNTRANSFER=>true,CURLOPT_CONNECTTIMEOUT=>3,CURLOPT_TIMEOUT=>8,
            CURLOPT_FOLLOWLOCATION=>false,CURLOPT_PROXY=>'',CURLOPT_PROTOCOLS=>CURLPROTO_HTTPS,
            CURLOPT_SSL_VERIFYPEER=>true,CURLOPT_SSL_VERIFYHOST=>2,CURLOPT_RESOLVE=>[$host . ':443:' . $ips[0]],CURLOPT_IPRESOLVE=>CURL_IPRESOLVE_V4]);
        $body = curl_exec($ch);
        $err = curl_errno($ch);
        $http = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        unset($ch);
        if ($body === false || $err) return ['status'=>'unknown','message'=>'钉钉鉴权结果无法确认'];
        if ($http === 429 || $http >= 500) return ['status'=>'retry','message'=>'钉钉鉴权暂时不可用'];
        if ($http !== 200) return ['status'=>'failed','message'=>'钉钉应用凭据被拒绝'];
        $j = json_decode((string)$body,true);
        if (!is_array($j) || empty($j['accessToken']) || !is_string($j['accessToken'])) return ['status'=>'failed','message'=>'钉钉未返回访问令牌'];
        self::$dingTokenCache[$cacheKey] = ['token'=>$j['accessToken'],'expires'=>time()+max(60,min(6600,(int)($j['expireIn'] ?? 7200)-120))];
        if (function_exists('cache')) {
            $entry=self::$dingTokenCache[$cacheKey];
            cache('six_notify_ding_'.$cacheKey,Vault::seal($entry),$entry['expires']-time());
        }
        return ['status'=>'sent','token'=>$j['accessToken']];
    }

    public static function send(string $kind, array $cfg, string $text, string $deliveryId): array
    {
        try {
            [$url,$headers,$body] = self::buildRequest($kind,$cfg,$text,$deliveryId);
            $dingApp = $kind === 'dingtalk' && empty($cfg['url']);
            if ($dingApp) {
                $token = self::dingToken($cfg);
                if ($token['status'] !== 'sent') return $token;
                $headers[] = 'x-acs-dingtalk-access-token: ' . $token['token'];
            }
            $host = parse_url($url, PHP_URL_HOST);
            $addresses = gethostbynamel($host);
            if (!$addresses) return ['status'=>'retry','message'=>'接收域名暂时无法解析'];
            foreach ($addresses as $ip) {
                if (!self::publicIp($ip)) {
                    return ['status'=>'failed','message'=>'接收域名解析到了非公网地址'];
                }
            }
            $ch = curl_init($url);
            curl_setopt_array($ch, [CURLOPT_POST=>true,CURLOPT_POSTFIELDS=>$body,CURLOPT_HTTPHEADER=>$headers,
                CURLOPT_RETURNTRANSFER=>true,CURLOPT_CONNECTTIMEOUT=>3,CURLOPT_TIMEOUT=>8,
                CURLOPT_FOLLOWLOCATION=>false,CURLOPT_PROXY=>'',CURLOPT_PROTOCOLS=>CURLPROTO_HTTPS,
                CURLOPT_SSL_VERIFYPEER=>true,CURLOPT_SSL_VERIFYHOST=>2,
                CURLOPT_RESOLVE=>[$host . ':443:' . $addresses[0]],CURLOPT_IPRESOLVE=>CURL_IPRESOLVE_V4]);
            $response='';
            curl_setopt($ch,CURLOPT_WRITEFUNCTION,static function ($ch,$chunk) use (&$response) {
                if (strlen($chunk)+strlen($response)>65536) return 0;
                $response.=$chunk;
                return strlen($chunk);
            });
            $received = curl_exec($ch);
            $errno = curl_errno($ch);
            $http = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
            unset($ch);
            if ($received === false || $errno) return ['status'=>'unknown','message'=>'网络结果无法确认，请人工核对'];
            return self::interpret($dingApp ? 'dingtalk_app' : $kind,$http,(string)$response);
        } catch (\Throwable $e) {
            return ['status'=>'failed','message'=>'渠道配置或消息格式错误'];
        }
    }
}
