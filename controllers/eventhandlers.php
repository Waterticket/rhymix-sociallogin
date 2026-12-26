<?php

namespace Rhymix\Modules\Sociallogin\Controllers;

use Context;
use FileHandler;
use MemberController;
use Rhymix\Modules\Sociallogin\Base;
use Rhymix\Modules\Sociallogin\Models\User as UserModel;

class EventHandlers extends Base
{
	/**
	 * Add member menu for SNS management.
	 */
	public function triggerAfterModuleObject(&$oModule)
	{
		if ($this->user->isMember() && (self::getConfig()->sns_manage ?? '') === 'Y')
		{
			MemberController::getInstance()->addMemberMenu('dispSocialloginSnsManage', 'sns_manage');
		}
	}

	/**
	 * Trigger before module handler.
	 */
	public function triggerBeforeModuleHandler(&$oModule)
	{
		$act = $oModule->act;
		$checkAct = false;

		// SNS로 재인증한 상태는 일정 시간이 지나면 만료. 회원 모듈에서 비밀번호로 인증한 상태에는 영향을 주지 않음
		if (isset($_SESSION['sociallogin_recheck_time']))
		{
			if (($_SESSION['rechecked_password_step'] ?? '') !== 'VALIDATE_PASSWORD')
			{
				unset($_SESSION['sociallogin_recheck_time']);
			}
			elseif ($_SESSION['sociallogin_recheck_time'] <= time() - UserModel::RECHECK_AUTH_LIFETIME)
			{
				unset($_SESSION['rechecked_password_step'], $_SESSION['sociallogin_recheck_time']);
			}
		}

		// SNS로 가입한 회원은 비밀번호 대신 가입한 SNS로 인증한 후 탈퇴
		if ($act === 'dispMemberLeave' && $this->user->isMember() && UserModel::getSignupSnsList($this->user->member_srl))
		{
			if (UserModel::isLeaveVerified() || (self::getConfig()->delete_member_forbid ?? '') === 'Y')
			{
				$redirect_act = 'dispSocialloginMemberLeave';
			}
			else
			{
				$_SESSION['sociallogin_target'] = $act;
				$redirect_act = 'dispSocialloginMemberAuthRecheck';
			}

			header('Location: ' . getNotEncodedUrl('', 'mid', 'member', 'act', $redirect_act), true, 302);
			Context::close();
			exit;
		}

		if($act === 'dispMemberModifyInfo' || $act === 'dispMemberModifyPassword')
		{
			if(($_SESSION['rechecked_password_step'] ?? '') !== 'VALIDATE_PASSWORD')
			{
				$checkAct = true;
			}
		}

		if(!$checkAct)
		{
			return;
		}
		else
		{
			$actTarget = $oModule->act;
		}

		$userSNSList = \Rhymix\Modules\Sociallogin\Models\User::getMemberSnsList(\Rhymix\Framework\Session::getMemberSrl(), 'recheck');
		if($userSNSList)
		{
			$redirect_url = getNotEncodedUrl('', 'mid', 'member', 'act', 'dispSocialloginMemberAuthRecheck');

			$_SESSION['sociallogin_target'] = $actTarget;
			header('Location: ' . $redirect_url, true, 302);
			Context::close();
			exit;
		}
	}

	/**
	 * Trigger before inserting new member.
	 **/
	public function triggerBeforeInsertMember(&$config)
	{
		// 추가 정보를 입력하는 동안 같은 SNS가 다른 회원에게 연결되었으면 중단
		$access_data = $_SESSION['sociallogin_access_data'] ?? null;
		if ($access_data && !empty($_SESSION['tmp_sociallogin_input_add_info']) && UserModel::getMemberSnsById($access_data->service_id, $access_data->service))
		{
			return new \BaseObject(-1, lang('sociallogin.msg_already_registed_sns'));
		}

		// SNS에서 받은 이메일 주소 또는 인증코드로 확인한 주소로 가입할 때만 메일 인증을 생략
		if (UserModel::isTrustedSignupEmail(strval(Context::get('email_address'))))
		{
			$config->enable_confirm = 'N';
		}
	}

	/**
	 * Trigger after inserting new member.
	 */
	public function triggerAfterInsertMember($obj)
	{
		$oMemberController = getController('member');
		$oSocialData = Connect::getSocialSignUpUserData();

		if(isset($_SESSION['tmp_sociallogin_input_add_info']['profile_dir']))
		{
			// 프로필 이미지 등록에 실패해도 가입과 SNS 연결은 계속 진행
			try
			{
				$oMemberController->insertProfileImage($obj->member_srl, $_SESSION['tmp_sociallogin_input_add_info']['profile_dir']);
			}
			catch (\Rhymix\Framework\Exception $e)
			{
			}

			FileHandler::removeFile($_SESSION['tmp_sociallogin_input_add_info']['profile_dir']);
		}

		if($oSocialData && isset($_SESSION['sociallogin_access_data']))
		{
			Connect::getInstance()->insertMemberSns($obj->member_srl, $_SESSION['sociallogin_access_data']);
		}
	}

	/**
	 * Trigger after deleting a member.
	 */
	public function triggerAfterDeleteMember($obj)
	{
		$args = new \stdClass;
		$args->member_srl = $obj->member_srl;
		$output = executeQueryArray('sociallogin.getMemberSns', $args);

		$sns_id = array();

		foreach ($output->data as $key => $val)
		{
			$sns_id[] = '[' . $val->service . '] ' . $val->service_id;

			// 지원이 종료된 서비스는 토큰 파기 없이 연결 정보만 삭제
			if (!self::isSupportedService($val->service) || !$oDriver = $this->getDriver($val->service))
			{
				continue;
			}

			// 토큰 파기
			$oDriver->disconnectMember($val);
		}

		executeQuery('sociallogin.deleteMemberSns', $args);

		// 로그 기록
		$info = new \stdClass;
		$info->service_id = implode(' | ', $sns_id);
		$info->nick_name = Context::get('logged_info')->nick_name ?? '';
		$info->member_srl = $obj->member_srl;
		self::logRecord('delete_member', $info);
	}

	/**
	 * Add an entry to the member menu.
	 */
	public function triggerMemberMenu()
	{
		if (!($member_srl = Context::get('target_srl')) || self::getConfig()->sns_profile != 'Y')
		{
			return;
		}

		if (!UserModel::memberUserSns($member_srl))
		{
			return;
		}

		getController('member')->addMemberPopupMenu(getUrl('', 'mid', Context::get('cur_mid'), 'act', 'dispSocialloginSnsProfile', 'member_srl', $member_srl), 'sns_profile', '');
	}
}
