<?php

namespace Rhymix\Modules\Sociallogin\Controllers;

use Context;
use FileHandler;
use MemberController;
use Rhymix\Modules\Sociallogin\Base;
use Rhymix\Modules\Sociallogin\Models\Config as ConfigModel;
use Rhymix\Modules\Sociallogin\Models\User as UserModel;

class EventHandlers extends Base
{
	/**
	 * Add member menu for SNS management, or show Google One Tap to guests.
	 */
	public function triggerAfterModuleObject(&$oModule)
	{
		if ($this->user->isMember() && (self::getConfig()->sns_manage ?? '') === 'Y')
		{
			MemberController::getInstance()->addMemberMenu('dispSocialloginSnsManage', 'sns_manage');
		}

		// 관리자 로그인 화면과, 진행 중인 가입이 취소될 수 있는 소셜로그인 화면에는 표시하지 않음
		if (!$this->user->isMember() && Context::getResponseMethod() === 'HTML' && str_starts_with(strval($oModule->act), 'disp')
			&& !in_array($oModule->module, ['admin', 'sociallogin'], true) && Context::get('module') !== 'admin'
			&& ConfigModel::isGoogleOneTapAvailable() && !isCrawler())
		{
			Context::loadFile(['./modules/sociallogin/views/js/google_one_tap.js', 'body']);
			Context::addHtmlFooter('<script type="application/json" id="sociallogin_google_one_tap">' . json_encode([
				'client_id' => self::getConfig()->google_client_id,
				'mid' => strval(Context::get('mid')),
				// 로그인이나 가입 화면은 로그인한 후 새로고침하면 오류가 표시되므로 첫 화면으로 이동
				'return_url' => $oModule->module === 'member' ? getNotEncodedUrl('') : '',
			], JSON_HEX_TAG | JSON_HEX_AMP | JSON_UNESCAPED_SLASHES) . '</script>');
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

			header('Location: ' . getNotEncodedUrl('', 'mid', self::getMemberMid(), 'act', $redirect_act), true, 302);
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
			$redirect_url = getNotEncodedUrl('', 'mid', self::getMemberMid(), 'act', 'dispSocialloginMemberAuthRecheck');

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
	 * 비밀번호 등 다른 방법으로 로그인하면 '최근 로그인' 표시를 제거
	 *
	 * 소셜 로그인도 이 트리거를 거치지만, 로그인을 마친 후 쿠키를 다시 저장하므로 구분하지 않음
	 */
	public function triggerAfterLogin()
	{
		ConfigModel::removeLastLoginService();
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
