<?php

namespace Rhymix\Modules\Sociallogin\Models;

use Context;
use MemberModel;
use Rhymix\Framework\Session;
use Rhymix\Modules\Sociallogin\Api\SocialLogin;
use Rhymix\Modules\Sociallogin\Base;

class User extends Base
{
	/**
	 * 탈퇴용 SNS 인증의 유효 시간 (초)
	 */
	public const LEAVE_AUTH_LIFETIME = 600;

	/**
	 * SNS 추가 연결과 비밀번호 변경을 위한 본인 확인의 유효 시간 (초)
	 */
	public const RECHECK_AUTH_LIFETIME = 600;

	/**
	 * @brief 회원 SNS
	 */
	public static function getMemberSnsList($member_srl = null, $type = 'login')
	{
		if(!$member_srl)
		{
			if(!Session::getMemberSrl())
			{
				return false;
			}
			$member_srl = Session::getMemberSrl();
		}
		
		$args = new \stdClass;
		$args->member_srl = $member_srl;
		$output = executeQueryArray('sociallogin.getMemberSns', $args);

		$memberSNSList = $output->data;

		$useSNSList = Config::getUseSNSList($type);
		foreach ($memberSNSList as $key => $userSNSData)
		{
			// 사용하지 않는 서비스는 인증할 수 없으므로 제외
			if (!isset($useSNSList[$userSNSData->service]))
			{
				unset($memberSNSList[$key]);
				continue;
			}
			$memberSNSList[$key]->auth_url = $useSNSList[$userSNSData->service]->auth_url;
		}

		return $memberSNSList;
	}

	/**
	 * 가입할 때 사용한 SNS 목록 (가입 후 추가로 연결한 SNS는 제외)
	 */
	public static function getSignupSnsList(int $member_srl): array
	{
		$member_info = MemberModel::getMemberInfoByMemberSrl($member_srl);
		if (empty($member_info->member_srl))
		{
			return [];
		}

		// memberUserPrev()와 같은 기준으로 가입 시 등록된 SNS를 구분
		$regdate_less = date('YmdHis', strtotime(sprintf('%s +1 minute', $member_info->regdate)));

		return array_filter(self::getMemberSnsList($member_srl, 'recheck') ?: [], function($sns_info) use($regdate_less) {
			return $sns_info->regdate < $regdate_less;
		});
	}

	/**
	 * 현재 로그인한 회원이 탈퇴를 위한 SNS 인증을 마쳤는지 확인
	 */
	public static function isLeaveVerified(): bool
	{
		$auth = $_SESSION['sociallogin_leave_auth'] ?? null;

		return $auth && $auth['member_srl'] === Session::getMemberSrl() && $auth['time'] > time() - self::LEAVE_AUTH_LIFETIME;
	}

	/**
	 * 현재 로그인한 회원이 새로운 SNS를 연결하기 위한 본인 확인을 마쳤는지 확인
	 */
	public static function isRegisterVerified(): bool
	{
		$auth = $_SESSION['sociallogin_register_auth'] ?? null;

		return $auth && $auth['member_srl'] === Session::getMemberSrl() && $auth['time'] > time() - self::RECHECK_AUTH_LIFETIME;
	}

	/**
	 * 현재 진행 중인 SNS 가입에서 추가 인증 없이 사용할 수 있는 SNS 이메일 주소이거나 인증코드로 확인한 주소인지 확인
	 */
	public static function isTrustedSignupEmail(string $email): bool
	{
		$signup_info = $_SESSION['tmp_sociallogin_input_add_info'] ?? null;
		if (!$signup_info || $email === '')
		{
			return false;
		}
		if (!empty($signup_info['email_trusted']) && $email === $signup_info['email_address'])
		{
			return true;
		}

		$auth = $_SESSION['sociallogin_email_code'] ?? null;
		return !empty($auth['verified']) && $email === $auth['email'];
	}

	/**
	 * 이미 입력되어 있어 추가 입력을 받지 않을 회원 정보 (항목 이름 => 기존 값)
	 */
	public static function getFilledFields(int $member_srl): array
	{
		$member_info = MemberModel::getMemberInfoByMemberSrl($member_srl);
		$member_info->signature = MemberModel::getSignature($member_srl);

		// 계정 정보는 비어 있더라도 이 화면에서 변경할 수 없음
		$filled = [];
		foreach (['user_id', 'email_address', 'nick_name'] as $name)
		{
			$filled[$name] = $member_info->{$name};
		}

		foreach (array_merge(array_column(MemberModel::getMemberConfig()->signupForm, 'name'), ['signature']) as $name)
		{
			$value = $member_info->{$name} ?? '';
			if (is_object($value))
			{
				// 이미지는 기존 파일을 유지하도록 값을 비워 둠
				$filled[$name] = null;
			}
			elseif (trim(implode('', (array)$value)) !== '' && !($name === 'birthday' && !intval($value)))
			{
				$filled[$name] = $value;
			}
		}

		// 비밀번호 해시가 새 비밀번호로 처리되지 않도록 항상 비워 둠 (빈 값이면 기존 비밀번호 유지)
		$filled['password'] = '';

		return $filled;
	}

	/**
	 * @param $service
	 * @param null $member_srl
	 * @return bool|object
	 */
	public static function getMemberSnsByService($service, $member_srl = null)
	{
		if(!$member_srl)
		{
			if (!Session::getMemberSrl())
			{
				return false;
			}
			$member_srl = Session::getMemberSrl();
		}
		if(!$service)
		{
			return false;
		}
		
		$args = new \stdClass();
		$args->service = $service;
		$args->member_srl = $member_srl;
		$output = executeQuery('sociallogin.getMemberSns', $args);
		
		return $output->data;
	}

	/**
	 * @brief SNS ID로 회원조회
	 */
	public static function getMemberSnsById($id, $service = null)
	{
		$args = new \stdClass;
		$args->service_id = $id;
		$args->service = $service;

		// DB는 대소문자를 구분하지 않으므로 다른 사람의 계정으로 로그인되지 않도록 ID가 정확히 일치하는지 확인
		foreach (executeQueryArray('sociallogin.getMemberSns', $args)->data ?: [] as $sns_info)
		{
			if (strval($sns_info->service_id) === strval($id))
			{
				return $sns_info;
			}
		}

		return null;
	}

	/**
	 * @brief SNS ID 첫 로그인 조회
	 */
	public static function getSnsUser($id, $service = null)
	{
		$args = new \stdClass;
		$args->service_id = $id;
		$args->service = $service;

		// getMemberSnsById()와 같은 이유로 ID가 정확히 일치하는지 확인
		foreach (executeQueryArray('sociallogin.getSnsUser', $args)->data ?: [] as $sns_user)
		{
			if (strval($sns_user->service_id) === strval($id))
			{
				return $sns_user;
			}
		}

		return null;
	}

	/**
	 * @brief SNS 유저여부
	 */
	public static function memberUserSns($member_srl = null)
	{
		$sns_list = self::getMemberSnsList($member_srl);

		if (!is_array($sns_list))
		{
			$sns_list = array($sns_list);
		}

		if (count($sns_list) > 0)
		{
			return true;
		}

		return false;
	}

	/**
	 * @brief 기존 유저여부 (가입일과 SNS 등록일이 같다면)
	 */
	public static function memberUserPrev($member_srl = null)
	{
		if (!$member_srl)
		{
			if (!Context::get('is_logged'))
			{
				return;
			}

			$member_srl = Context::get('logged_info')->member_srl;
		}

		$member_info = MemberModel::getMemberInfoByMemberSrl($member_srl);

		$args = new \stdClass;
		$args->regdate_less = date('YmdHis', strtotime(sprintf('%s +1 minute', $member_info->regdate)));
		$args->member_srl = $member_srl;

		if (!executeQuery('sociallogin.getMemberSns', $args)->data)
		{
			return true;
		}

		return false;
	}
	
	/**
	 * 외부 레이아웃과 스킨에서 호출하는 소셜 로그인 버튼. 설정된 스킨의 _login_buttons 템플릿을 사용하고, 없으면 modern 스킨으로 대체
	 *
	 * @param string $type login 또는 signup (버튼 문구만 달라짐)
	 */
	public static function getSocialloginButtons($type = 'login')
	{
		// SNS 로그인을 사용하지 않거나 선택한 서비스가 없으면 출력하지 않음
		if (!SocialLogin::isEnabled())
		{
			return '';
		}

		$skin_path = \Mobile::isFromMobilePhone() ? 'm.skins/' . self::getConfig()->mskin : 'skins/' . self::getConfig()->skin;
		$oTemplate = new \Rhymix\Framework\Template('modules/sociallogin/' . $skin_path, '_login_buttons');
		if (!$oTemplate->exists())
		{
			$oTemplate = new \Rhymix\Framework\Template('modules/sociallogin/skins/modern', '_login_buttons');
		}
		$oTemplate->setVars(['sns_button_type' => $type]);
		return $oTemplate->compile();
	}
}
