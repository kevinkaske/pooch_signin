<?php
declare(strict_types=1);

namespace PoochSignin\Tests;

use MysqliDb;
use PHPUnit\Framework\TestCase;
use PoochDb;
use Throwable;

/** A fresh members + members_identities schema (from setup/'s migration) in DB_TEST_DATABASE, default pooch_signin_test */
final class TestDatabase
{
	public static function connect(TestCase $test): MysqliDb
	{
		$env = fn (string $k, string $d): string => (string) (getenv($k) ?: $d);
		$name = $env('DB_TEST_DATABASE', 'pooch_signin_test');
		try {
			mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
			$server = new \mysqli($env('DB_HOST', '127.0.0.1'), $env('DB_USERNAME', 'root'), $env('DB_PASSWORD', ''), '', (int) $env('DB_PORT', '3306'));
			$server->query("CREATE DATABASE IF NOT EXISTS `{$name}` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
			$server->close();
		} catch (Throwable $e) {
			$test->markTestSkipped('MySQL not available: '.$e->getMessage());
		}
		$db = new PoochDb($env('DB_HOST', '127.0.0.1'), $env('DB_USERNAME', 'root'), $env('DB_PASSWORD', ''), $name, (int) $env('DB_PORT', '3306'), 'utf8mb4');
		$db->rawQuery('DROP TABLE IF EXISTS members_identities');
		$db->rawQuery('DROP TABLE IF EXISTS members');
		$db->rawQuery('CREATE TABLE members (id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY, name VARCHAR(190) NULL) ENGINE=InnoDB');
		$migration = (string) file_get_contents(dirname(__DIR__).'/setup/20260101000000_create_signin_identities.php');
		preg_match('/CREATE TABLE .*?COLLATE=utf8mb4_unicode_ci/s', $migration, $m);
		$db->rawQuery(str_replace(['signin_identities', 'user_id', 'users (id)'], ['members_identities', 'member_id', 'members (id)'], $m[0]));
		return $db;
	}
}
