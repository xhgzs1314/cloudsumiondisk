<?php
declare(strict_types=1);

namespace App\Services\Payment;

/**
 * 易支付协议核心（P2 A-06 从 pay-api 迁移；保留 MD5 签名协议，恢复 TLS 校验）
 */
final class EpayCore
{
    private string $pid;
    private string $key;
    private string $submitUrl;
    private string $mapiUrl;
    private string $apiUrl;
    private string $signType = 'MD5';

    /** @param array{apiurl:string,pid:string,key:string} $config */
    public function __construct(array $config)
    {
        $this->pid = (string)($config['pid'] ?? '');
        $this->key = (string)($config['key'] ?? '');
        $apiurl = rtrim((string)($config['apiurl'] ?? ''), '/') . '/';
        $this->submitUrl = $apiurl . 'submit.php';
        $this->mapiUrl = $apiurl . 'mapi.php';
        $this->apiUrl = $apiurl . 'api.php';
    }

    /** @param array<string,mixed> $params */
    public function pagePay(array $params, string $button = '正在跳转'): string
    {
        $param = $this->buildRequestParam($params);
        $html = '<form id="dopay" action="' . htmlspecialchars($this->submitUrl, ENT_QUOTES, 'UTF-8') . '" method="post">';
        foreach ($param as $k => $v) {
            $html .= '<input type="hidden" name="' . htmlspecialchars((string)$k, ENT_QUOTES, 'UTF-8')
                . '" value="' . htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8') . '"/>';
        }
        $html .= '<input type="submit" value="' . htmlspecialchars($button, ENT_QUOTES, 'UTF-8')
            . '"></form><script>document.getElementById("dopay").submit();</script>';
        return $html;
    }

    /** @param array<string,mixed> $params */
    public function verify(array $params): bool
    {
        if (empty($params) || !isset($params['sign']) || !is_string($params['sign'])) {
            return false;
        }
        return hash_equals($this->getSign($params), $params['sign']);
    }

    /** @return array<string,mixed> */
    public function queryByOutTradeNo(string $outTradeNo, int $timeout = 5): array
    {
        $url = $this->apiUrl . '?act=order&pid=' . rawurlencode($this->pid)
            . '&key=' . rawurlencode($this->key)
            . '&out_trade_no=' . rawurlencode($outTradeNo);
        $response = $this->getHttpResponse($url, null, $timeout);
        if ($response === null || $response === '') {
            return ['status' => 'unknown', 'raw' => ''];
        }
        $arr = json_decode($response, true);
        return is_array($arr) ? $arr : ['status' => 'unknown', 'raw' => $response];
    }

    /** @param array<string,mixed> $param */
    private function buildRequestParam(array $param): array
    {
        $param['sign'] = $this->getSign($param);
        $param['sign_type'] = $this->signType;
        return $param;
    }

    /** @param array<string,mixed> $param */
    private function getSign(array $param): string
    {
        ksort($param);
        $signstr = '';
        foreach ($param as $k => $v) {
            if ($k !== 'sign' && $k !== 'sign_type' && $v !== '' && $v !== null) {
                $signstr .= $k . '=' . $v . '&';
            }
        }
        $signstr = substr($signstr, 0, -1);
        $signstr .= $this->key;
        return md5($signstr);
    }

    private function getHttpResponse(string $url, ?string $post = null, int $timeout = 10): ?string
    {
        $ch = curl_init($url);
        curl_setopt($ch, CURLOPT_TIMEOUT, $timeout);
        curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, min(3, $timeout));
        curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, true);
        curl_setopt($ch, CURLOPT_SSL_VERIFYHOST, 2);
        curl_setopt($ch, CURLOPT_HTTPHEADER, ['Accept: */*', 'Accept-Language: zh-CN,zh;q=0.8', 'Connection: close']);
        curl_setopt($ch, CURLOPT_HEADER, false);
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        if ($post !== null) {
            curl_setopt($ch, CURLOPT_POST, true);
            curl_setopt($ch, CURLOPT_POSTFIELDS, $post);
        }
        $response = curl_exec($ch);
        $err = curl_error($ch);
        curl_close($ch);
        if ($response === false) {
            \App\Support\Logger::warning('epay http error: ' . $err);
            return null;
        }
        return (string)$response;
    }
}
