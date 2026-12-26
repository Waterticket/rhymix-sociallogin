<?php

namespace Rhymix\Modules\Sociallogin\Models;

use Context;
use MemberModel;
use Rhymix\Framework\Session;
use Rhymix\Modules\Sociallogin\Base;

class User extends Base
{
	/**
	 * 탈퇴용 SNS 인증의 유효 시간 (초)
	 */
	public const LEAVE_AUTH_LIFETIME = 600;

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

		return executeQuery('sociallogin.getMemberSns', $args)->data;
	}

	/**
	 * @brief SNS ID 첫 로그인 조회
	 */
	public static function getSnsUser($id, $service = null)
	{
		$args = new \stdClass;
		$args->service_id = $id;
		$args->service = $service;

		return executeQuery('sociallogin.getSnsUser', $args)->data;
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
	
	public static function getSocialloginButtons($type = 'login')
	{
		$snsList = Config::getUseSNSList();
		
		$buff = [];
		$buff[] = '<ul class="sociallogin_login">';
		$signString = ($type === 'signup') ? 'Sign up' : 'Sign in';
		foreach ($snsList as $key => $sns)
		{
			$ucfirstName = ucfirst($sns->name);
			$buff[] = "<li><div class=\"sociallogin_{$sns->name}\">";
			$buff[] = "<a class=\"loginBtn\" href=\"{$sns->auth_url}\"><span class=\"icon\"></span>";
			$buff[] = "<span class=\"buttonText\"> {$signString} with {$ucfirstName}</span>";
			$buff[] = '</a></div></li>';
		}
		$buff[] = '</ul>';
		
		return implode('', $buff);
	}
}
