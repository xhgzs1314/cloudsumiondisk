<?php
declare(strict_types=1);

namespace App\Services;

/**
 * 多匙受控不可用异常：Redis 或独立见证签名服务不可达时抛出，
 * 由 MultiKeyService 统一映射为 503「接入服务暂时不可用，请稍后再试」，
 * 绝不降级为免验证、绝不由主应用本地兜底签发 B_token。
 */
final class MultiKeyUnavailableException extends \RuntimeException
{
}
