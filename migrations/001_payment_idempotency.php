<?php
/**
 * 支付幂等与密码升级字段（P0 S-11 / S-07）
 * orders 增加金额、状态、幂等键、用户、支付时间；user/users 保持 password 列（varchar255 已够存 hash）。
 * P2 A-04：改 PDO + 幂等列/索引判断，支持空库与已有库。
 */
return [
    'description' => 'orders 支付幂等字段',
    'up' => function (PDO $pdo) {
        $db = $pdo->query('SELECT DATABASE()')->fetchColumn();
        $columns = [
            'amount' => 'DECIMAL(10,2) NULL DEFAULT NULL',
            'status' => "varchar(16) NOT NULL DEFAULT 'pending'",
            'idempotency_key' => 'varchar(128) NULL DEFAULT NULL',
            'user_id' => 'varchar(255) NULL DEFAULT NULL',
            'paid_at' => 'datetime NULL DEFAULT NULL',
        ];
        $stmt = $pdo->prepare('SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = ? AND TABLE_NAME = ? AND COLUMN_NAME = ?');
        foreach ($columns as $column => $definition) {
            $stmt->execute([$db, 'orders', $column]);
            if ((int)$stmt->fetchColumn() === 0) {
                $pdo->exec("ALTER TABLE `orders` ADD COLUMN `$column` $definition");
            }
        }
        $stmt = $pdo->prepare('SELECT COUNT(*) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = ? AND TABLE_NAME = ? AND INDEX_NAME = ?');
        $stmt->execute([$db, 'orders', 'uniq_orders_idem']);
        if ((int)$stmt->fetchColumn() === 0) {
            $pdo->exec('CREATE UNIQUE INDEX `uniq_orders_idem` ON `orders` (`idempotency_key`)');
        }
    },
    'down' => function (PDO $pdo) {
        $db = $pdo->query('SELECT DATABASE()')->fetchColumn();
        $stmt = $pdo->prepare('SELECT COUNT(*) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = ? AND TABLE_NAME = ? AND INDEX_NAME = ?');
        $stmt->execute([$db, 'orders', 'uniq_orders_idem']);
        if ((int)$stmt->fetchColumn() > 0) {
            $pdo->exec('DROP INDEX `uniq_orders_idem` ON `orders`');
        }
        $columns = ['amount', 'status', 'idempotency_key', 'user_id', 'paid_at'];
        $chk = $pdo->prepare('SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = ? AND TABLE_NAME = ? AND COLUMN_NAME = ?');
        $existing = [];
        foreach ($columns as $column) {
            $chk->execute([$db, 'orders', $column]);
            if ((int)$chk->fetchColumn() > 0) {
                $existing[] = "DROP COLUMN `$column`";
            }
        }
        if ($existing) {
            $pdo->exec('ALTER TABLE `orders` ' . implode(', ', $existing));
        }
    },
];
