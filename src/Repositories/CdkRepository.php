<?php
declare(strict_types=1);

namespace App\Repositories;

use App\Support\Database;
use PDO;

/**
 * cdk（兑换码）数据访问
 */
final class CdkRepository
{
    /** @return array<int,array<string,mixed>> */
    public function listAll(): array
    {
        return Database::pdo()->query('SELECT `cdk`,`used`,`canuse`,`vips`,`words` FROM `cdk`')->fetchAll() ?: [];
    }

    public function findByCode(string $code): ?array
    {
        $stmt = Database::pdo()->prepare('SELECT `cdk`,`used`,`canuse`,`vips`,`words` FROM `cdk` WHERE `cdk` = ? LIMIT 1');
        $stmt->execute([$code]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return $row ?: null;
    }

    public function findByCodeForUpdate(PDO $pdo, string $code): ?array
    {
        $stmt = $pdo->prepare('SELECT `cdk`,`used`,`canuse`,`vips`,`words` FROM `cdk` WHERE `cdk` = ? LIMIT 1 FOR UPDATE');
        $stmt->execute([$code]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return $row ?: null;
    }

    public function exists(string $code): bool
    {
        return $this->findByCode($code) !== null;
    }

    public function insert(string $code, int $used, int $canuse, int $vips, string $words): void
    {
        $stmt = Database::pdo()->prepare(
            'INSERT INTO `cdk` (`cdk`,`used`,`canuse`,`vips`,`words`) VALUES (?,?,?,?,?)'
        );
        $stmt->execute([$code, $used, $canuse, $vips, $words]);
    }

    public function incrementUsed(PDO $pdo, string $code): void
    {
        $stmt = $pdo->prepare('UPDATE `cdk` SET `used` = `used` + 1 WHERE `cdk` = ?');
        $stmt->execute([$code]);
    }

    public function delete(string $code): bool
    {
        $stmt = Database::pdo()->prepare('DELETE FROM `cdk` WHERE `cdk` = ?');
        $stmt->execute([$code]);
        return $stmt->rowCount() > 0;
    }

    /** @param array<int,string> $allowed */
    public function updateField(string $code, string $field, mixed $value, array $allowed): bool
    {
        if (!in_array($field, $allowed, true)) {
            return false;
        }
        $stmt = Database::pdo()->prepare("UPDATE `cdk` SET `{$field}` = ? WHERE `cdk` = ?");
        $stmt->execute([$value, $code]);
        return $stmt->rowCount() > 0;
    }
}
