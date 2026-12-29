<?php

namespace Rhymix\Modules\Sociallogin\Tests\Cases\Integration;

use Rhymix\Framework\DB;
use Rhymix\Modules\Sociallogin\Install;
use Rhymix\Modules\Sociallogin\Models\LogCleaner;
use Rhymix\Modules\Sociallogin\Tests\Lib\Fixture;
use Rhymix\Modules\Sociallogin\Tests\Lib\TestCase;

/**
 * 설치, 업데이트, 인증 기록 자동삭제
 */
class InstallTest extends TestCase
{
	protected function _triggers(): array
	{
		return (new \ReflectionProperty(Install::class, '_insert_triggers'))->getValue();
	}

	protected function _count(): int
	{
		return Fixture::count('module_trigger', "module = 'sociallogin'");
	}

	public function testInstalledState(): void
	{
		foreach (['sociallogin', 'sociallogin_logs', 'sociallogin_user'] as $table)
		{
			$this->ok(DB::getInstance()->isTableExists($table), $table);
		}
		$this->same([], glob(\RX_BASEDIR . 'modules/sociallogin/schemas/sociallogin_log.xml'), '예전 테이블의 스키마가 없어야 한다');
		$this->same(count($this->_triggers()), $this->_count());
		$this->same(false, Install::getInstance()->checkUpdate(), '설치 직후에는 업데이트할 것이 없어야 한다');
	}

	public function testUpdateRepairsTriggersOnce(): void
	{
		[$name, $position, $class, $method] = $this->_triggers()[0];
		\ModuleController::getInstance()->deleteTrigger($name, 'sociallogin', $class, $method, $position);
		\ModuleController::getInstance()->insertTrigger('document.insertDocument', 'sociallogin', 'controller', 'triggerInsertDocumentAfter', 'after');
		$this->same(true, Install::getInstance()->checkUpdate());
		for ($i = 0; $i < 2; $i++)
		{
			$this->ok(Install::getInstance()->moduleUpdate()->toBool(), '업데이트 성공');
			$this->same([count($this->_triggers()), false], [$this->_count(), Install::getInstance()->checkUpdate()], '빠진 트리거를 등록하고 예전 트리거를 지운다');
		}
	}

	/** 예전 버전의 짧은 service_id 컬럼은 OIDC의 긴 sub를 잘라 다른 사람과 구분하지 못한다. */
	public function testUpdateWidensServiceIdWithoutLosingData(): void
	{
		Fixture::link(Fixture::member(), 'google', 'google-1');
		foreach (['sociallogin', 'sociallogin_user'] as $table)
		{
			DB::getInstance()->modifyColumn($table, 'service_id', 'varchar', 128, null, true);
		}
		$this->same(true, Install::getInstance()->checkUpdate());
		Install::getInstance()->moduleUpdate();
		$this->same([255, 'google-1', false], [(int)DB::getInstance()->getColumnInfo('sociallogin', 'service_id')->size, Fixture::rows('SELECT service_id FROM sociallogin')[0]->service_id, Install::getInstance()->checkUpdate()]);
	}

	public function testUpdateAddsEmailForwarding(): void
	{
		Fixture::link(Fixture::member(), 'apple', 'apple-1');
		DB::getInstance()->dropColumn('sociallogin', 'email_forwarding');
		$this->same(true, Install::getInstance()->checkUpdate());
		$this->ok(Install::getInstance()->moduleUpdate()->toBool(), '업데이트 성공');
		$this->same([true, 1, false], [DB::getInstance()->isColumnExists('sociallogin', 'email_forwarding'), Fixture::count('sociallogin'), Install::getInstance()->checkUpdate()]);
	}

	public function testReinstallKeepsConfig(): void
	{
		Fixture::config(['sns_login' => 'N', 'skin' => 'default']);
		Install::getInstance()->moduleInstall();
		$this->same(['N', 'default', 'google-id'], [Fixture::savedConfig()->sns_login, Fixture::savedConfig()->skin, Fixture::savedConfig()->google_client_id]);

		\ModuleController::getInstance()->insertModuleConfig('sociallogin', null);
		DB::getInstance()->query("DELETE FROM module_config WHERE module = 'sociallogin'");
		\Rhymix\Framework\Cache::clearAll();
		Fixture::newRequest();
		Install::getInstance()->moduleInstall();
		$this->same(['Y', 'modern'], [Fixture::savedConfig()->sns_login, Fixture::savedConfig()->skin], '처음 설치하면 소셜 로그인을 켜고 modern 스킨을 사용한다');
	}

	public function testUninstallRemovesTriggers(): void
	{
		try
		{
			Install::getInstance()->moduleUninstall();
			$this->same(0, $this->_count(), '삭제한 모듈의 트리거가 남으면 안 된다');
		}
		finally
		{
			Fixture::newRequest();
			Install::getInstance()->moduleUpdate();
		}
	}

	public function testLogCleanerDeletesOnlyOldRecords(): void
	{
		foreach ([0, 29, 31] as $days)
		{
			DB::getInstance()->query("INSERT INTO `sociallogin_logs` (category, content, ipaddress, regdate) VALUES ('login', ?, '127.0.0.1', ?)", [$days, date('Y-m-d H:i:s', strtotime("-{$days} day"))]);
		}
		foreach ([0, -5, '', 'abc'] as $days)
		{
			Fixture::config(['delete_auto_log_record' => $days]);
			LogCleaner::run();
			$this->same(3, Fixture::count('sociallogin_logs'), '자동삭제를 사용하지 않는 값: ' . json_encode($days));
		}
		Fixture::config(['delete_auto_log_record' => '30']);
		LogCleaner::run();
		$this->same(['0', '29'], array_column(Fixture::rows('SELECT content FROM sociallogin_logs ORDER BY regdate DESC'), 'content'));
	}

	public function testLogCleanerSchedule(): void
	{
		$before = config('queue.enabled');
		try
		{
			\Rhymix\Framework\Config::set('queue.enabled', true);
			Fixture::config(['delete_auto_log_record' => 30]);
			$this->same(false, LogCleaner::isSynced());
			LogCleaner::sync();
			LogCleaner::sync();
			$this->same([1, true], [Fixture::count('task_schedule', 'handler = ?', [LogCleaner::HANDLER]), LogCleaner::isSynced()], '한 번만 등록한다');
			$this->ok(is_callable(LogCleaner::HANDLER), '큐에서 실행할 수 있어야 한다');

			Fixture::config(['delete_auto_log_record' => 0]);
			LogCleaner::sync();
			$this->same(0, LogCleaner::getTaskSrl(), '자동삭제를 끄면 해제한다');
		}
		finally
		{
			\Rhymix\Framework\Config::set('queue.enabled', $before);
			DB::getInstance()->query('DELETE FROM task_schedule WHERE handler = ?', [LogCleaner::HANDLER]);
		}
	}

	protected function _createQuery(string $table): string
	{
		return preg_replace('/ AUTO_INCREMENT=\d+/', '', Fixture::rows("SHOW CREATE TABLE `{$table}`")[0]->{'Create Table'});
	}

	/** 새로 설치하면 새 테이블만 만들고, 예전 테이블이 있어도 건드리지 않는다. */
	public function testInstallCreatesOnlyNewLogTable(): void
	{
		$db = DB::getInstance();
		$installed = $this->_createQuery('sociallogin_logs');
		// MySQL 8.0은 정수의 표시 너비를 생략하고, MariaDB는 숫자 기본값에 따옴표를 붙이지 않는다
		$normalized = preg_replace(['/\bbigint\(\d+\)/', "/DEFAULT '0'/"], ['bigint', 'DEFAULT 0'], $installed);
		foreach ([
			'`log_srl` bigint NOT NULL AUTO_INCREMENT', 'PRIMARY KEY (`log_srl`)', "`member_srl` bigint NOT NULL DEFAULT 0",
			'`regdate` datetime NOT NULL', 'KEY `idx_service_regdate` (`service`,`regdate`)', 'KEY `idx_category_regdate` (`category`,`regdate`)',
		] as $definition)
		{
			$this->ok(str_contains($normalized, $definition), "{$definition}: {$installed}");
		}
		foreach (['log_srl', 'member_srl', 'category', 'content', 'act', 'ipaddress', 'regdate'] as $column)
		{
			$this->same(true, $db->getColumnInfo('sociallogin_logs', $column)->notnull, "{$column}: NOT NULL");
		}
		foreach (['service', 'result', 'error_code'] as $column)
		{
			$info = $db->getColumnInfo('sociallogin_logs', $column);
			$this->same([false, null], [$info->notnull, $info->default_value], "{$column}: DEFAULT NULL");
		}
		$this->ok(!str_contains($installed, 'micro_time') && !str_contains($installed, 'idx_result_regdate'), $installed);

		$this->ok($db->dropTable('sociallogin_logs')->toBool(), '테이블 삭제');
		getController('install')->installModule('sociallogin', './modules/sociallogin');
		$this->same([$installed, false], [$this->_createQuery('sociallogin_logs'), $db->isTableExists('sociallogin_log')], '예전 테이블은 만들지 않는다');

		Fixture::legacyLogTable();
		$legacy = $this->_createQuery('sociallogin_log');
		$db->dropTable('sociallogin_logs');
		getController('install')->installModule('sociallogin', './modules/sociallogin');
		$this->same([$installed, $legacy, 1], [$this->_createQuery('sociallogin_logs'), $this->_createQuery('sociallogin_log'), Fixture::count('sociallogin_log')], '예전 테이블을 그대로 둔다');
	}

	public function testUpdateKeepsLegacyLogTable(): void
	{
		$db = DB::getInstance();
		$installed = $this->_createQuery('sociallogin_logs');
		Fixture::legacyLogTable();
		$legacy = $this->_createQuery('sociallogin_log');
		$this->same(false, Install::getInstance()->checkUpdate(), '예전 테이블만으로는 업데이트를 요구하지 않는다');
		$db->dropTable('sociallogin_logs');
		$this->same(true, Install::getInstance()->checkUpdate());
		// 테이블이 없는데 삭제 쿼리를 실행하면 경고가 발생해 실패한다
		Fixture::config(['delete_auto_log_record' => 30]);
		LogCleaner::run();
		Fixture::loginAdmin();
		Fixture::call('Admin', 'dispSocialloginAdminLogRecord');
		$this->same([0, 1, []], [\Context::get('total_count'), \Context::get('page'), \Context::get('log_record_list') ?: []], '업데이트하기 전에도 인증 기록 화면을 열 수 있다');
		for ($i = 0; $i < 2; $i++)
		{
			$this->ok(Install::getInstance()->moduleUpdate()->toBool(), '업데이트 성공');
			$this->same([$installed, false], [$this->_createQuery('sociallogin_logs'), Install::getInstance()->checkUpdate()], '새로 설치한 테이블과 같아야 한다');
			$this->same([$legacy, '예전 기록'], [$this->_createQuery('sociallogin_log'), Fixture::rows('SELECT content FROM sociallogin_log')[0]->content], '예전 테이블을 변경하거나 삭제하지 않는다');
		}
		$this->same([], Fixture::logs(), '예전 기록을 옮기지 않는다');

		try
		{
			Install::getInstance()->moduleUninstall();
			$this->same(1, Fixture::count('sociallogin_log'), '모듈을 삭제해도 예전 테이블은 그대로 둔다');
		}
		finally
		{
			Fixture::newRequest();
			Install::getInstance()->moduleUpdate();
		}
	}
}
