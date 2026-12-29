<?php

namespace Rhymix\Modules\Sociallogin;

use ModuleController;
use ModuleModel;
use Rhymix\Framework\DB;

class Install extends Base
{
	protected static $_insert_triggers = array(
		array('moduleObject.proc', 'after', 'Controllers\EventHandlers', 'triggerAfterModuleObject'),
		array('moduleHandler.init', 'before', 'Controllers\EventHandlers', 'triggerBeforeModuleHandler'),
		array('member.procMemberInsert', 'before', 'Controllers\EventHandlers', 'triggerBeforeInsertMember'),
		array('member.insertMember', 'after', 'Controllers\EventHandlers', 'triggerAfterInsertMember'),
		array('member.deleteMember', 'after', 'Controllers\EventHandlers', 'triggerAfterDeleteMember'),
		array('member.doLogin', 'after', 'Controllers\EventHandlers', 'triggerAfterLogin'),
		array('member.getMemberMenu', 'after', 'Controllers\EventHandlers', 'triggerMemberMenu'),
	);

	protected static $_delete_triggers = array(
		array('moduleObject.proc', 'after', 'controller', 'triggerModuleObjectAfter'),
		array('moduleObject.proc', 'before', 'Controllers\EventHandlers', 'triggerBeforeModuleObject'),
		array('member.procMemberInsert', 'before', 'controller', 'triggerProcInsertMemberBefore'),
		array('member.insertMember', 'after', 'controller', 'triggerInsertMemberAfter'),
		array('member.deleteMember', 'after', 'controller', 'triggerDeleteMember'),
		array('member.getMemberMenu', 'after', 'controller', 'triggerMemberMenu'),
		array('document.insertDocument', 'after', 'controller', 'triggerInsertDocumentAfter'),
		array('document.insertDocument', 'after', 'Controllers\EventHandlers', 'triggerAfterInsertDocument'),
	);

	public function moduleInstall()
	{
		// 최초 설치 시에만 소셜 로그인 사용과 modern 스킨을 기본으로 지정하고, 기존 설정이 있으면 건드리지 않음
		if (!ModuleModel::getModuleConfig('sociallogin'))
		{
			$output = ModuleController::getInstance()->insertModuleConfig('sociallogin', (object)[
				'sns_login' => 'Y',
				'skin' => 'modern',
				'mskin' => 'modern',
			]);
			if (!$output->toBool())
			{
				return $output;
			}
		}

		return new \BaseObject();
	}

	public function checkUpdate()
	{
		foreach (self::$_insert_triggers as $trigger)
		{
			if (!ModuleModel::getTrigger($trigger[0], $this->module, $trigger[2], $trigger[3], $trigger[1]))
			{
				return true;
			}
		}
		foreach (self::$_delete_triggers as $trigger)
		{
			if (ModuleModel::getTrigger($trigger[0], $this->module, $trigger[2], $trigger[3], $trigger[1]))
			{
				return true;
			}
		}
		return count(self::_getTablesToWiden()) > 0 || !DB::getInstance()->isColumnExists('sociallogin', 'email_forwarding') || !DB::getInstance()->isTableExists('sociallogin_logs') || !Models\LogCleaner::isSynced();
	}

	public function moduleUpdate()
	{
		$oModuleController = ModuleController::getInstance();
		foreach (self::$_insert_triggers as $trigger)
		{
			if (!ModuleModel::getTrigger($trigger[0], $this->module, $trigger[2], $trigger[3], $trigger[1]))
			{
				$oModuleController->insertTrigger($trigger[0], $this->module, $trigger[2], $trigger[3], $trigger[1]);
			}
		}
		foreach (self::$_delete_triggers as $trigger)
		{
			if (ModuleModel::getTrigger($trigger[0], $this->module, $trigger[2], $trigger[3], $trigger[1]))
			{
				$oModuleController->deleteTrigger($trigger[0], $this->module, $trigger[2], $trigger[3], $trigger[1]);
			}
		}
		foreach (self::_getTablesToWiden() as $table_name)
		{
			$output = DB::getInstance()->modifyColumn($table_name, 'service_id', 'varchar', 255, null, true);
			if (!$output->toBool())
			{
				return $output;
			}
		}

		// Apple 이메일 가리기 주소의 메일 전달 상태
		if (!DB::getInstance()->isColumnExists('sociallogin', 'email_forwarding'))
		{
			$output = DB::getInstance()->addColumn('sociallogin', 'email_forwarding', 'char', 1, null, false, 'refresh_token');
			if (!$output->toBool())
			{
				return $output;
			}
		}

		// 인증 기록 테이블. 예전 테이블(sociallogin_log)은 변경하거나 삭제하지 않으며, 관리자가 직접 삭제할 수 있음
		if (!DB::getInstance()->isTableExists('sociallogin_logs'))
		{
			$output = DB::getInstance()->createTable($this->module_path . 'schemas/sociallogin_logs.xml');
			if (!$output->toBool())
			{
				return $output;
			}
		}

		Models\LogCleaner::sync();

		return new \BaseObject(0, 'success_updated');
	}

	public function moduleUninstall()
	{
		\Rhymix\Framework\Queue::cancelScheduledTask(Models\LogCleaner::getTaskSrl());

		foreach (array_merge(self::$_insert_triggers, self::$_delete_triggers) as $trigger)
		{
			if (ModuleModel::getTrigger($trigger[0], $this->module, $trigger[2], $trigger[3], $trigger[1]))
			{
				ModuleController::getInstance()->deleteTrigger($trigger[0], $this->module, $trigger[2], $trigger[3], $trigger[1]);
			}
		}

		return new \BaseObject();
	}

	public function recompileCache()
	{
		
	}

	/**
	 * OpenID Connect의 sub는 최대 255자이므로 service_id 컬럼을 늘려야 하는 테이블 목록
	 */
	protected static function _getTablesToWiden(): array
	{
		return array_filter(['sociallogin', 'sociallogin_user'], function($table_name) {
			$column = DB::getInstance()->getColumnInfo($table_name, 'service_id');
			return $column && $column->dbtype === 'varchar' && $column->size < 255;
		});
	}
}
