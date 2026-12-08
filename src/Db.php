<?php
namespace App;

use PDO;

final class Db
{
    private static ?PDO $pdo = null;

    public static function pdo(): PDO
    {
        if (self::$pdo) {
            return self::$pdo;
        }
        $dsn = getenv('DB_DSN') ?: 'sqlite:' . dirname(__DIR__) . '/data/app.sqlite';
        $pdo = new PDO($dsn, getenv('DB_USER') ?: null, getenv('DB_PASS') ?: null, [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        ]);
        $sqlite = str_starts_with($dsn, 'sqlite:');
        if ($sqlite) {
            $pdo->exec('PRAGMA foreign_keys = ON; PRAGMA journal_mode = WAL;');
        }
        $id = $sqlite ? 'INTEGER PRIMARY KEY AUTOINCREMENT' : 'BIGSERIAL PRIMARY KEY';
        $blob = 'TEXT';
        $pdo->exec("CREATE TABLE IF NOT EXISTS usuarios (id $id, email TEXT UNIQUE NOT NULL, nome TEXT NOT NULL, senha_hash TEXT NOT NULL, criado_em TEXT NOT NULL)");
        $pdo->exec("CREATE TABLE IF NOT EXISTS empresas (id $id, usuario_id BIGINT NOT NULL REFERENCES usuarios(id) ON DELETE CASCADE, dados TEXT NOT NULL,
            cert_pfx $blob, cert_senha $blob, cert_titular TEXT, cert_validade TEXT, ambiente INTEGER NOT NULL DEFAULT 2, atualizado_em TEXT NOT NULL)");
        $pdo->exec("CREATE TABLE IF NOT EXISTS transportadoras (id $id, usuario_id BIGINT NOT NULL REFERENCES usuarios(id) ON DELETE CASCADE, dados TEXT NOT NULL)");
        $pdo->exec("CREATE TABLE IF NOT EXISTS notas (id $id, usuario_id BIGINT NOT NULL REFERENCES usuarios(id) ON DELETE CASCADE, empresa_id BIGINT NOT NULL REFERENCES empresas(id) ON DELETE CASCADE,
            serie TEXT, numero TEXT, ndi TEXT, total NUMERIC, chave TEXT, status TEXT NOT NULL DEFAULT 'rascunho', cstat TEXT, xmotivo TEXT, protocolo TEXT, ambiente INTEGER,
            xml TEXT NOT NULL, xml_autorizado TEXT, criado_em TEXT NOT NULL, atualizado_em TEXT NOT NULL)");
        // Estado da tela (DI e campos) para reabrir e corrigir o rascunho.
        try {
            $pdo->exec('ALTER TABLE notas ADD COLUMN estado TEXT');
        } catch (\Throwable $e) {
            // coluna já existe
        }
        return self::$pdo = $pdo;
    }

    public static function one(string $sql, array $p = []): ?array
    {
        $st = self::pdo()->prepare($sql);
        $st->execute($p);
        $r = $st->fetch();
        return $r ?: null;
    }

    public static function all(string $sql, array $p = []): array
    {
        $st = self::pdo()->prepare($sql);
        $st->execute($p);
        return $st->fetchAll();
    }

    public static function run(string $sql, array $p = []): int
    {
        $st = self::pdo()->prepare($sql);
        $st->execute($p);
        return $st->rowCount();
    }

    public static function insert(string $sql, array $p = []): int
    {
        $st = self::pdo()->prepare($sql);
        $st->execute($p);
        return (int) self::pdo()->lastInsertId();
    }
}
