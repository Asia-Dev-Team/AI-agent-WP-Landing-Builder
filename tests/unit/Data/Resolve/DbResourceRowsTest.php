<?php

declare(strict_types=1);

namespace AsiaDevTeam\LandingBuilder\Tests\Data\Resolve;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use AsiaDevTeam\LandingBuilder\Data\Resolve\Storage\DbResourceRows;
use AsiaDevTeam\LandingBuilder\Db\Schema;

/** SQL of DbResourceRows on the $wpdb stub: the API field "key" is the column res_key (filters, sort, rows). */
#[CoversClass(DbResourceRows::class)]
final class DbResourceRowsTest extends TestCase
{
	private \TrlTestWpdb $db;

	private mixed $previous = null;

	protected function setUp(): void
	{
		trl_tests_reset_wp_state();
		$this->previous = $GLOBALS['wpdb'] ?? null;
		$this->db = trl_tests_wpdb();
	}

	protected function tearDown(): void
	{
		$GLOBALS['wpdb'] = $this->previous;
		trl_tests_reset_wp_state();
	}

	public function testKeyMapsToResKeyInFiltersSortAndRows(): void
	{
		$row = ['id' => 'res_01000000000000000000000001', 'external_id' => null, 'project_id' => 'prj_01000000000000000000000001', 'type' => 'variables', 'res_key' => 'prices', 'payload' => '{"variables":{}}', 'revision' => '2', 'draft_payload' => null, 'draft_base_revision' => null, 'status' => 'active', 'created_at' => '2026-12-01 00:00:00', 'updated_at' => '2026-12-01 00:00:00', 'created_by' => '0', 'updated_by' => '0'];
		$this->db->on('/^SELECT COUNT\(\*\)/', '1');
		$this->db->on('/^SELECT \* FROM `wp_trl_resources`/', [$row]);
		$rows = new DbResourceRows(new Schema());
		$res = $rows->list(['project_id' => 'prj_01000000000000000000000001', 'key' => 'prices'], null, 'key', 'asc', 10, 0);
		$sql = $this->db->queriesMatching('/^SELECT \* FROM `wp_trl_resources`/')[0];
		self::assertStringContainsString("`res_key` = 'prices'", $sql);
		self::assertStringContainsString('ORDER BY `res_key` ASC', $sql);
		self::assertSame(1, $res['total']);
		self::assertSame('prices', $res['items'][0]['key']);
		self::assertArrayNotHasKey('res_key', $res['items'][0]);
		self::assertSame(2, $res['items'][0]['revision']);
		self::assertSame(['variables' => []], $res['items'][0]['payload']);
	}
}
