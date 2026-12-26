<?php

namespace Rhymix\Modules\Sociallogin\Models;

use Rhymix\Modules\Sociallogin\Base;

class Config extends Base
{
	/**
	 * 소셜로그인을 사용하는지 검사
	 * @return bool
	 */
	public static function isEnabled()
	{
		$config = self::getConfig();
		
		if(!is_array($config->sns_services))
		{
			return false;
		}
		
		if(count($config->sns_services) <= 0)
		{
			return false;
		}
		else
		{
			return true;
		}
	}
	
	/**
	 * SNS가 인증을 보증하지 않는 이메일 주소를 인증코드로 확인하는지 검사. 회원 모듈의 메일 인증이 꺼져 있으면 사용할 수 없음
	 */
	public static function isEmailVerificationEnabled(): bool
	{
		return self::getConfig()->verify_unverified_email === 'Y' && \MemberModel::getMemberConfig()->enable_confirm === 'Y';
	}

	/**
	 * Google One Tap을 표시할 수 있는지 검사. Google 서비스를 끄거나 삭제해도 One Tap 설정은 유지되므로 함께 확인
	 */
	public static function isGoogleOneTapAvailable(): bool
	{
		$config = self::getConfig();
		return $config->use_google_one_tap === 'Y' && ($config->sns_login ?? '') === 'Y' && in_array('google', $config->sns_services, true) && !empty($config->google_client_id);
	}

	public static function getUseSNSList($type = 'login')
	{
		$config = self::getConfig();
		$sns_auth_list = array();
		foreach ($config->sns_services as $key => $sns_name)
		{
			$sns_auth_list[$sns_name] = new \stdClass();
			$sns_auth_list[$sns_name]->name = $sns_name;
			$sns_auth_list[$sns_name]->auth_url = self::getAuthUrl($sns_name, $type);

			// 화면 표시 정보 (아이콘과 색상은 OpenID Connect 제공자에만 있음)
			$display = OidcProvider::getDisplay($sns_name);
			$sns_auth_list[$sns_name]->title = self::getServiceName($sns_name);
			$sns_auth_list[$sns_name]->icon_url = $display->icon_url ?? '';
			$sns_auth_list[$sns_name]->bg_color = $display->bg_color ?? '';
			$sns_auth_list[$sns_name]->text_color = $display->text_color ?? '';
			$sns_auth_list[$sns_name]->is_oidc = $display !== null;
		}
		
		return $sns_auth_list;
	}

	/**
	 * @brief SNS 인증 URL
	 */
	public static function getAuthUrl($service, $type)
	{
		return getUrl('', 'mid', \Context::get('mid'), 'act', 'dispSocialloginConnectSns', 'service', $service, 'type', $type, 'redirect', $_SERVER['QUERY_STRING']);
	}
}
