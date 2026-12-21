<?php
/**
 * 测试用最小 S3 兼容对象存储（Q-09/Q-10 DPTL 浏览器 E2E）
 *
 * 启动：php -S 127.0.0.1:18125 tests/tools/mock-s3.php
 * 仅实现测试所需子集：CreateMultipartUpload / UploadPart(PUT，含预签名) / ListParts / Complete / Abort /
 * PutObject / GetObject(HEAD/GET，支持 Range 与 CORS 预检) / DeleteObject。
 * 数据落盘 storage/test-mock-s3/（已忽略，测试结束删除）；不校验签名（签名逻辑由真实 S3 测试覆盖）。
 */
declare(strict_types=1);

ini_set('display_errors', '0');
error_reporting(E_ALL);

$base = dirname(__DIR__, 2) . '/storage/test-mock-s3';
$objectsDir = $base . '/objects';
$uploadsDir = $base . '/uploads';
if (!is_dir($objectsDir)) {
    @mkdir($objectsDir, 0777, true);
}
if (!is_dir($uploadsDir)) {
    @mkdir($uploadsDir, 0777, true);
}

function cors_headers(): void
{
    $origin = (string)($_SERVER['HTTP_ORIGIN'] ?? '');
    header('Access-Control-Allow-Origin: ' . ($origin !== '' ? $origin : '*'));
    header('Access-Control-Allow-Methods: GET, HEAD, PUT, POST, DELETE, OPTIONS');
    $reqHeaders = (string)($_SERVER['HTTP_ACCESS_CONTROL_REQUEST_HEADERS'] ?? '');
    header('Access-Control-Allow-Headers: ' . ($reqHeaders !== '' ? $reqHeaders : '*'));
    header('Access-Control-Expose-Headers: ETag, Content-Range, Content-Length, Accept-Ranges, x-amz-request-id');
    header('Access-Control-Max-Age: 600');
    header('Vary: Origin');
}

function xml_response(int $status, string $xml): void
{
    http_response_code($status);
    header('Content-Type: application/xml; charset=utf-8');
    echo $xml;
    exit;
}

function object_path(string $objectsDir, string $bucket, string $key): string
{
    return $objectsDir . '/' . hash('sha256', $bucket . "\0" . $key);
}

const BUCKET = 'csdtest';

$method = strtoupper((string)($_SERVER['REQUEST_METHOD'] ?? 'GET'));
if ($method === 'OPTIONS') {
    cors_headers();
    http_response_code(200);
    header('Content-Length: 0');
    exit;
}

$uri = (string)($_SERVER['REQUEST_URI'] ?? '/');
$path = (string)(parse_url($uri, PHP_URL_PATH) ?? '/');
$decodedPath = rawurldecode($path);
$query = $_GET;
$prefix = '/' . BUCKET . '/';
if (!str_starts_with($decodedPath, '/' . BUCKET)) {
    // 测试用固定桶；其他桶返回 NoSuchBucket
    xml_response(404, '<?xml version="1.0" encoding="UTF-8"?><Error><Code>NoSuchBucket</Code><Message>no such bucket</Message></Error>');
}
$key = ltrim(substr($decodedPath, strlen('/' . BUCKET)), '/');
$uploadId = (string)($query['uploadId'] ?? '');
$partNumber = isset($query['partNumber']) ? (int)$query['partNumber'] : 0;
$isMultipartCreate = $method === 'POST' && array_key_exists('uploads', $query);

cors_headers();

if ($isMultipartCreate) {
    $uploadId = bin2hex(random_bytes(16));
    $dir = $uploadsDir . '/' . $uploadId;
    @mkdir($dir . '/parts', 0777, true);
    file_put_contents($dir . '/state.json', json_encode(['bucket' => BUCKET, 'key' => $key, 'parts' => new stdClass()]));
    xml_response(200, '<?xml version="1.0" encoding="UTF-8"?>'
        . '<InitiateMultipartUploadResult xmlns="http://s3.amazonaws.com/doc/2006-03-01/">'
        . '<Bucket>' . htmlspecialchars(BUCKET, ENT_XML1) . '</Bucket>'
        . '<Key>' . htmlspecialchars($key, ENT_XML1) . '</Key>'
        . '<UploadId>' . $uploadId . '</UploadId>'
        . '</InitiateMultipartUploadResult>');
}

if ($uploadId !== '') {
    $dir = $uploadsDir . '/' . preg_replace('/[^a-f0-9]/', '', $uploadId);
    if (!is_dir($dir) || !is_file($dir . '/state.json')) {
        xml_response(404, '<?xml version="1.0" encoding="UTF-8"?><Error><Code>NoSuchUpload</Code><Message>no such upload</Message></Error>');
    }
    $state = json_decode((string)file_get_contents($dir . '/state.json'), true);
    $storedKey = (string)($state['key'] ?? $key);
    $parts = is_array($state['parts'] ?? null) ? $state['parts'] : [];

    if ($method === 'PUT' && $partNumber > 0) {
        $body = (string)file_get_contents('php://input');
        $etag = '"' . md5($body) . '"';
        file_put_contents($dir . '/parts/' . $partNumber . '.bin', $body);
        $parts[(string)$partNumber] = ['size' => strlen($body), 'etag' => $etag, 'at' => gmdate('c')];
        $state['parts'] = $parts;
        file_put_contents($dir . '/state.json', json_encode($state));
        http_response_code(200);
        header('ETag: ' . $etag);
        header('Content-Length: 0');
        exit;
    }
    if ($method === 'GET') {
        $xml = '<?xml version="1.0" encoding="UTF-8"?>'
            . '<ListPartsResult xmlns="http://s3.amazonaws.com/doc/2006-03-01/">'
            . '<Bucket>' . htmlspecialchars(BUCKET, ENT_XML1) . '</Bucket>'
            . '<Key>' . htmlspecialchars($storedKey, ENT_XML1) . '</Key>'
            . '<UploadId>' . htmlspecialchars($uploadId, ENT_XML1) . '</UploadId>'
            . '<PartNumberMarker>0</PartNumberMarker><NextPartNumberMarker>0</NextPartNumberMarker>'
            . '<MaxParts>1000</MaxParts><IsTruncated>false</IsTruncated>';
        ksort($parts, SORT_NUMERIC);
        foreach ($parts as $num => $part) {
            $xml .= '<Part><PartNumber>' . (int)$num . '</PartNumber><LastModified>2026-01-01T00:00:00.000Z</LastModified>'
                . '<ETag>' . htmlspecialchars((string)$part['etag'], ENT_XML1) . '</ETag>'
                . '<Size>' . (int)$part['size'] . '</Size></Part>';
        }
        $xml .= '</ListPartsResult>';
        xml_response(200, $xml);
    }
    if ($method === 'POST') {
        $raw = (string)file_get_contents('php://input');
        preg_match_all('#<Part>\s*<PartNumber>(\d+)</PartNumber>\s*<ETag>([^<]+)</ETag>\s*</Part>#i', $raw, $matches, PREG_SET_ORDER);
        $ordered = [];
        foreach ($matches as $m) {
            $ordered[(int)$m[1]] = trim(str_replace('&quot;', '"', html_entity_decode($m[2], ENT_QUOTES | ENT_XML1)));
        }
        ksort($ordered, SORT_NUMERIC);
        $target = object_path($objectsDir, BUCKET, $storedKey);
        $out = fopen($target, 'wb');
        if ($out === false) {
            xml_response(500, '<?xml version="1.0" encoding="UTF-8"?><Error><Code>InternalError</Code><Message>write failed</Message></Error>');
        }
        $hash = hash_init('md5');
        foreach ($ordered as $num => $etag) {
            $partFile = $dir . '/parts/' . $num . '.bin';
            if (!is_file($partFile)) {
                fclose($out);
                xml_response(400, '<?xml version="1.0" encoding="UTF-8"?><Error><Code>InvalidPart</Code><Message>missing part ' . $num . '</Message></Error>');
            }
            $data = (string)file_get_contents($partFile);
            fwrite($out, $data);
            hash_update($hash, $data);
        }
        fclose($out);
        $etag = '"' . hash_final($hash) . '-multi"';
        // 清理上传状态
        foreach (glob($dir . '/parts/*') ?: [] as $f) {
            @unlink($f);
        }
        @unlink($dir . '/state.json');
        @rmdir($dir . '/parts');
        @rmdir($dir);
        xml_response(200, '<?xml version="1.0" encoding="UTF-8"?>'
            . '<CompleteMultipartUploadResult xmlns="http://s3.amazonaws.com/doc/2006-03-01/">'
            . '<Location>/' . htmlspecialchars(BUCKET . '/' . $storedKey, ENT_XML1) . '</Location>'
            . '<Bucket>' . htmlspecialchars(BUCKET, ENT_XML1) . '</Bucket>'
            . '<Key>' . htmlspecialchars($storedKey, ENT_XML1) . '</Key>'
            . '<ETag>' . htmlspecialchars($etag, ENT_XML1) . '</ETag>'
            . '</CompleteMultipartUploadResult>');
    }
    if ($method === 'DELETE') {
        foreach (glob($dir . '/parts/*') ?: [] as $f) {
            @unlink($f);
        }
        @unlink($dir . '/state.json');
        @rmdir($dir . '/parts');
        @rmdir($dir);
        http_response_code(204);
        header('Content-Length: 0');
        exit;
    }
    xml_response(405, '<?xml version="1.0" encoding="UTF-8"?><Error><Code>MethodNotAllowed</Code></Error>');
}

$objectFile = object_path($objectsDir, BUCKET, $key);

if ($method === 'PUT') {
    $body = (string)file_get_contents('php://input');
    file_put_contents($objectFile, $body);
    $etag = '"' . md5($body) . '"';
    http_response_code(200);
    header('ETag: ' . $etag);
    header('Content-Length: 0');
    exit;
}
if ($method === 'DELETE') {
    @unlink($objectFile);
    http_response_code(204);
    header('Content-Length: 0');
    exit;
}
if ($method === 'HEAD' || $method === 'GET') {
    if (!is_file($objectFile)) {
        if ($method === 'HEAD') {
            http_response_code(404);
            header('Content-Length: 0');
            exit;
        }
        xml_response(404, '<?xml version="1.0" encoding="UTF-8"?><Error><Code>NoSuchKey</Code><Message>The specified key does not exist.</Message></Error>');
    }
    $size = (int)filesize($objectFile);
    $etag = '"' . md5_file($objectFile) . '"';
    header('ETag: ' . $etag);
    header('Accept-Ranges: bytes');
    header('Cache-Control: no-store');
    $rangeHeader = (string)($_SERVER['HTTP_RANGE'] ?? '');
    if ($method === 'HEAD') {
        http_response_code(200);
        header('Content-Length: ' . $size);
        exit;
    }
    if ($rangeHeader !== '' && preg_match('/^bytes=(\d+)-(\d*)$/', trim($rangeHeader), $m)) {
        $start = (int)$m[1];
        $end = $m[2] === '' ? $size - 1 : (int)$m[2];
        if ($start > $end || $end >= $size || $start < 0) {
            http_response_code(416);
            header('Content-Range: bytes */' . $size);
            header('Content-Length: 0');
            exit;
        }
        $length = $end - $start + 1;
        http_response_code(206);
        header('Content-Range: bytes ' . $start . '-' . $end . '/' . $size);
        header('Content-Length: ' . $length);
        $fp = fopen($objectFile, 'rb');
        fseek($fp, $start);
        echo (string)fread($fp, $length);
        fclose($fp);
        exit;
    }
    http_response_code(200);
    header('Content-Length: ' . $size);
    readfile($objectFile);
    exit;
}

xml_response(405, '<?xml version="1.0" encoding="UTF-8"?><Error><Code>MethodNotAllowed</Code><Message>' . htmlspecialchars($method, ENT_XML1) . '</Message></Error>');
