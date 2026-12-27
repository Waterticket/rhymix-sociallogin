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
		foreach (['sociallogin', 'sociallogin_log', 'sociallogin_user'] as $table)
		{
			$this->ok(DB::getInstance()->isTableExists($table), $table);
		}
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
			DB::getInstance()->query("INSERT INTO `sociallogin_log` (category, content, micro_time, ipaddress, regdate) VALUES ('login', ?, '0', '127.0.0.1', ?)", [$days, date('YmdHis', strtotime("-{$days} day"))]);
		}
		foreach ([0, -5, '', 'abc'] as $days)
		{
			Fixture::config(['delete_auto_log_record' => $days]);
			LogCleaner::run();
			$this->same(3, Fixture::count('sociallogin_log'), '자동삭제를 사용하지 않는 값: ' . json_encode($days));
		}
		Fixture::config(['delete_auto_log_record' => '30']);
		LogCleaner::run();
		$this->same(['0', '29'], array_column(Fixture::rows('SELECT content FROM sociallogin_log ORDER BY regdate DESC'), 'content'));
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
}
