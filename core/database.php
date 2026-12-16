<?php

class DB
{
	/** The single PDO connection for the request; opened on first use. */
	private static ?PDO $pdo = null;

	public static function connection(): PDO
	{
		if (self::$pdo !== null) {
			return self::$pdo;
		}

		$driver = $_ENV['DB_DRIVER'] ?? getenv('DB_DRIVER') ?: 'pgsql';
		$host   = $_ENV['DB_HOST'] ?? getenv('DB_HOST') ?: '127.0.0.1';
		$port   = $_ENV['DB_PORT'] ?? getenv('DB_PORT') ?: '5432';
		$db     = $_ENV['DB_NAME'] ?? $_ENV['DB_DATABASE'] ?? getenv('DB_NAME') ?: getenv('DB_DATABASE') ?: 'pasar_kampus';
		$user   = $_ENV['DB_USER'] ?? $_ENV['DB_USERNAME'] ?? getenv('DB_USER') ?: getenv('DB_USERNAME') ?: 'postgres';
		$pass   = $_ENV['DB_PASS'] ?? $_ENV['DB_PASSWORD'] ?? getenv('DB_PASS') ?: getenv('DB_PASSWORD') ?: 'postgres';
		$sslmode = $_ENV['DB_SSLMODE'] ?? getenv('DB_SSLMODE') ?: (($host === '127.0.0.1' || $host === 'localhost') ? 'disable' : 'prefer');

		try {
			$dsn = "$driver:host=$host;port=$port;dbname=$db";
			if ($driver === 'pgsql') $dsn .= ";sslmode=$sslmode";

			self::$pdo = new PDO($dsn, $user, $pass);

			self::$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
		} catch (PDOException $e) {
			error_log('Koneksi database gagal: ' . $e->getMessage());
			$detail = (defined('DB_DEBUG') && DB_DEBUG === true) ? ': ' . $e->getMessage() : '.';
			die('Koneksi database gagal' . $detail);
		}

		return self::$pdo;
	}

	public static function fetch(PDOStatement $stmt)
	{
		return $stmt->fetch(PDO::FETCH_ASSOC);
	}

	public static function fetchAll(PDOStatement $stmt, bool $assoc = true)
	{
		return $stmt->fetchAll($assoc ? PDO::FETCH_ASSOC : PDO::FETCH_NUM);
	}

	public static function fetchColumn(PDOStatement $stmt)
	{
		return $stmt->fetchAll(PDO::FETCH_COLUMN);
	}

	public static function query(string $query, array $bind = [], ?string $callback = null)
	{
		if ($callback !== null && !in_array($callback, ['fetch', 'fetchAll', 'fetchColumn'], true)) {
			throw new InvalidArgumentException('Callback must be fetch, fetchAll, or fetchColumn.');
		}

		if (defined('DB_DEBUG') && DB_DEBUG === true) {
			error_log('[SQL] ' . $query . ' ' . json_encode($bind, JSON_UNESCAPED_UNICODE));
		}

		$stmt = self::connection()->prepare($query);
		$stmt->execute($bind);

		if ($callback === null) {
			return $stmt;
		}

		if ($callback === 'fetchAll') {
			return self::fetchAll($stmt, $bind === [] || is_string(array_key_first($bind)));
		}

		return self::{$callback}($stmt);
	}
}
