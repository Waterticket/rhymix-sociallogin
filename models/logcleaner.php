<?php

namespace Rhymix\Modules\Sociallogin\Models;

use Rhymix\Framework\DB;
use Rhymix\Framework\Queue;
use Rhymix\Modules\Sociallogin\Base;

/**
 * 보관 기간이 지난 인증 기록의 자동삭제
 *
 * 라이믹스 큐에 매일 한 번 실행하는 예약 작업으로 등록하고, 큐를 사용할 수 없으면 관리자 페이지에 접속할 때 삭제
 */
class LogCleaner extends Base
{
	public const INTERVAL = '35 4 * * *';
	public const HANDLER = self::class . '::run';

	/**
	 * 보관 기간이 지난 인증 기록을 삭제. 보관 기간은 실행할 때마다 설정에서 읽으므로 기간을 바꿔도 다시 등록할 필요가 없음
	 */
	public static function run(): void
	{
		$days = intval(self::getConfig()->delete_auto_log_record);
		if ($days < 1)
		{
			return;
		}

		// 모듈을 업데이트하기 전에는 인증 기록 테이블이 없음
		if (!DB::getInstance()->isTableExists('sociallogin_logs'))
		{
			return;
		}

		$output = executeQuery('sociallogin.deleteLogRecordLess', [
			'regdate_less' => date('Y-m-d H:i:s', strtotime(sprintf('-%d day', $days))),
		]);
		if (!$output->toBool())
		{
			trigger_error('sociallogin log cleanup failed: ' . $output->getMessage(), \E_USER_WARNING);
		}
	}

	/**
	 * 큐가 켜져 있고 자동삭제를 사용하는 경우에만 예약 작업이 필요함
	 */
	public static function isNeeded(): bool
	{
		return config('queue.enabled') && intval(self::getConfig()->delete_auto_log_record) > 0;
	}

	public static function isSynced(): bool
	{
		return self::isNeeded() === (self::getTaskSrl() > 0);
	}

	/**
	 * 현재 설정에 맞게 예약 작업을 등록하거나 해제
	 */
	public static function sync(): void
	{
		if (self::isSynced())
		{
			return;
		}

		if (self::isNeeded())
		{
			Queue::addTaskAtInterval(self::INTERVAL, self::HANDLER);
		}
		else
		{
			Queue::cancelScheduledTask(self::getTaskSrl());
		}
	}

	/**
	 * 등록된 예약 작업의 번호. 없으면 0
	 */
	public static function getTaskSrl(): int
	{
		$stmt = DB::getInstance()->query("SELECT task_srl FROM task_schedule WHERE task_type = 'interval' AND handler = ? LIMIT 1", [self::HANDLER]);
		return $stmt ? intval($stmt->fetchAll()[0]->task_srl ?? 0) : 0;
	}
}
