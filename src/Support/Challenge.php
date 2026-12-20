<?php
declare(strict_types=1);

namespace App\Support;

/**
 * 入馆算式挑战（P0 S-01 改造：严格语法 + 手写四则运算 + HMAC）
 */
final class Challenge
{
    public static function evalSafe(string $expression): ?int
    {
        $expression = trim($expression);
        if (!preg_match('/^\d+(?:\s*[+\-*\/]\s*\d+){1,6}$/', $expression)) {
            return null;
        }
        preg_match_all('/\d+|[+\-*\/]/', $expression, $matches);
        $tokens = $matches[0];
        $terms = [];
        $currentOp = '+';
        foreach ($tokens as $token) {
            if (in_array($token, ['+', '-', '*', '/'], true)) {
                $currentOp = $token;
                continue;
            }
            $num = (int)$token;
            if ($currentOp === '+') {
                $terms[] = [1, $num];
            } elseif ($currentOp === '-') {
                $terms[] = [-1, $num];
            } elseif ($currentOp === '*') {
                $idx = count($terms) - 1;
                $terms[$idx][1] *= $num;
            } elseif ($currentOp === '/') {
                if ($num === 0) {
                    return null;
                }
                $idx = count($terms) - 1;
                $terms[$idx][1] = intdiv($terms[$idx][1], $num);
            }
        }
        $result = 0;
        foreach ($terms as $term) {
            $result += $term[0] * $term[1];
        }
        return $result;
    }

    public static function secret(): string
    {
        return hash('sha256', (string)Config::get('app_key', '') . '|arithmetic-challenge');
    }

    public static function sign(string $expression, int $result): string
    {
        return hash_hmac('sha256', $expression . '|' . $result, self::secret());
    }

    public static function verify(string $expression, string $answer, string $signature): bool
    {
        $expected = self::evalSafe($expression);
        if ($expected === null) {
            return false;
        }
        if (!hash_equals(self::sign($expression, $expected), $signature)) {
            return false;
        }
        return (string)$expected === trim($answer);
    }

    /** @return array{expression:string,result:int,sig:string} */
    public static function generate(int $levels = 4, int $maxValue = 30): array
    {
        $operators = ['+', '-', '+', '-'];
        $expression = (string)random_int(1, $maxValue);
        for ($i = 1; $i <= $levels; $i++) {
            $operator = $operators[array_rand($operators)];
            $number = random_int(1, $maxValue);
            $expression .= " $operator $number";
        }
        $result = (int)self::evalSafe($expression);
        return ['expression' => $expression, 'result' => $result, 'sig' => self::sign($expression, $result)];
    }
}
