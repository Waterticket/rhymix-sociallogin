<?php

namespace Rhymix\Modules\Sociallogin;

use Context;
use ModuleModel;

class Base extends \ModuleObject
{
	/**
	 * 인증 기록의 결과. 인증 요청처럼 아직 결과가 없는 기록은 비워 둠
	 */
	public const RESULT_SUCCESS = 'success';
	public const RESULT_CANCEL = 'cancel';
	public const RESULT_ERROR = 'error';

	public static $config = null;

	public static $default_services = array(
		'twitter',
		'google',
		'naver',
		'kakao',
		'apple',
	);

	public static function getConfig()
	{
		if(self::$config === null)
		{
			$config = ModuleModel::getModuleConfig('sociallogin') ?: new \stdClass();

			if (empty($config->delete_auto_log_record))
			{
				$config->delete_auto_log_record = 0;
			}

			if (empty($config->skin))
			{
				$config->skin = 'default';
			}

			if (empty($config->mskin))
			{
				$config->mskin = 'default';
			}

			if (empty($config->sns_follower_count))
			{
				$config->sns_follower_count = 0;
			}

			if (empty($config->sns_services))
			{
				$config->sns_services = [];
			}

			// 지원이 종료된 서비스가 기존 설정에 남아 있어도 무시
			$config->sns_services = array_values(array_intersect($config->sns_services, self::getAvailableServices($config)));

			if (empty($config->sns_input_add_info))
			{
				$config->sns_input_add_info = [];
			}

			// 토큰은 관리자가 선택한 경우에만 보관
			$config->store_token = ($config->store_token ?? '') === 'Y' ? 'Y' : 'N';
			$config->privacy_policy_url = $config->privacy_policy_url ?? '';
			$config->verify_unverified_email = ($config->verify_unverified_email ?? '') === 'Y' ? 'Y' : 'N';
			$config->use_google_one_tap = ($config->use_google_one_tap ?? '') === 'Y' ? 'Y' : 'N';
			// 이 설정이 없던 버전에서 업데이트한 사이트를 포함해, 관리자가 끄지 않았으면 사용
			$config->use_last_login = ($config->use_last_login ?? '') === 'N' ? 'N' : 'Y';

			self::$config = $config;
		}

		return self::$config;
	}

	/**
	 * 사용할 수 있는 서비스 목록 (기본 서비스와 등록된 OpenID Connect 제공자)
	 */
	public static function getAvailableServices(?object $config = null): array
	{
		return array_merge(self::$default_services, array_keys(Models\OidcProvider::getList($config)));
	}

	public static function isSupportedService(string $service, ?object $config = null): bool
	{
		return in_array($service, self::getAvailableServices($config), true);
	}

	/**
	 * 화면에 표시할 서비스 이름. 내부 구분값 twitter는 호환을 위해 유지하고 이름만 X로 표시
	 *
	 * OpenID Connect 제공자의 이름은 관리자가 입력한 값이므로 출력할 때 이스케이프해야 함
	 */
	public static function getServiceName(string $service): string
	{
		if (Models\OidcProvider::isValidKey($service))
		{
			return (Models\OidcProvider::getProvider($service)->name ?? '') ?: 'OpenID Connect';
		}

		return $service === 'twitter' ? 'X' : ucfirst($service);
	}

	/**
	 * 회원 화면의 mid. 회원 설정에서 바꿀 수 있으므로 'member'를 직접 쓰지 않음
	 */
	public static function getMemberMid(): string
	{
		return (\MemberModel::getMemberConfig()->mid ?? '') ?: 'member';
	}

	/**
	 * Get Library for sns
	 * @param $driver_name
	 * @return Drivers\Base
	 */
	public static function getDriver(string $driver_name): Drivers\Base
	{
		if (!self::isSupportedService($driver_name))
		{
			throw new \Rhymix\Framework\Exceptions\InvalidRequest;
		}

		if (Models\OidcProvider::isValidKey($driver_name))
		{
			return Drivers\Oidc::getProviderInstance($driver_name);
		}

		$class_name = '\\Rhymix\\Modules\\Sociallogin\\Drivers\\' . ucfirst($driver_name);
		return $class_name::getInstance();
	}

	/**
	 * @param service
	 * @return mixed
	 */
	public static function getDriverAuthData($service)
	{
		return $_SESSION['sociallogin_driver_auth'][$service] ?? null;
	}

	/**
	 * @param $service
	 * @param $type
	 * @param $value
	 * @return bool
	 */
	public static function setDriverAuthData($service, $type, $value)
	{
		if(!$service)
		{
			return false;
		}
		if(!isset($_SESSION['sociallogin_driver_auth'][$service]))
		{
			$_SESSION['sociallogin_driver_auth'][$service] = new \stdClass();
		}
		if($type == 'token')
		{
			$_SESSION['sociallogin_driver_auth'][$service]->token = $value;
		}
		else if ($type == 'profile')
		{
			$_SESSION['sociallogin_driver_auth'][$service]->profile = $value + ['email_address' => null, 'nick_name' => null, 'profile_image' => null, 'url' => null]; // 서비스가 제공하지 않은 항목은 null
		}
		else
		{
			unset($_SESSION['sociallogin_driver_auth'][$service]);
			return false;
		}
		return true;
	}

	/**
	 * Clear session info
	 */
	public static function clearSession()
	{
		unset($_SESSION['sociallogin_driver_auth']);
		unset($_SESSION['sociallogin_auth']);
		unset($_SESSION['sociallogin_access_data']);
		unset($_SESSION['tmp_sociallogin_input_add_info']);
		unset($_SESSION['sociallogin_current']);
		unset($_SESSION['sociallogin_pending_login']);
		unset($_SESSION['sociallogin_agreed']);
		unset($_SESSION['sociallogin_email_code']);
	}

	/**
	 * 로그인 또는 가입을 마친 후 이동할 주소 (회원 설정 참조)
	 */
	public static function getAfterLoginUrl(): string
	{
		return ModuleModel::getModuleConfig('member')->after_login_url ?: getNotEncodedUrl('', 'mid', $_SESSION['sociallogin_current']['mid'] ?? '', 'act', '');
	}

	/**
	 * 인증 기록에 저장할 오류 코드로 변환. 번역된 문구처럼 코드가 아닌 값은 기본값으로 대신함
	 */
	public static function normalizeErrorCode($code, string $default = 'unknown_error'): string
	{
		$code = is_scalar($code) ? preg_replace('/^sociallogin\./', '', strval($code)) : '';
		return preg_match('/^[a-zA-Z0-9_.-]{1,64}$/D', $code) ? $code : $default;
	}

	/**
	 * @brief 로그기록
	 *
	 * 로그인, 등록, 재인증은 $info의 service, result, error_code를 저장하고, 나머지는 $act에 따라 정해진 값을 저장
	 **/
	public static function logRecord($act, $info = null)
	{
		if (!is_object($info))
		{
			$info = Context::getRequestVars();
		}

		$args = new \stdClass;

		switch ($act)
		{
			case 'procSocialloginSnsClear' :
				$args->category = 'sns_clear';
				$args->content = sprintf(lang('sns_connect_clear'), $info->sns);
				$args->service = $info->sns;
				$args->result = self::RESULT_SUCCESS;
				break;

			case 'procSocialloginAppleNotification' :
				$args->category = 'sns_notification';
				$args->content = sprintf(lang('sociallogin.sns_connect_notification'), $info->sns, lang('sociallogin.apple_event_' . $info->type));
				$args->member_srl = $info->member_srl;
				$args->service = $info->sns;
				$args->result = self::RESULT_SUCCESS;
				break;

			case 'dispSocialloginConnectSns' :
				$args->category = 'auth_request';
				$args->content = sprintf(lang('sns_connect_auth_request'), $info->sns);
				$args->service = $info->sns;
				break;

			case 'procSocialloginCallback' :
			case 'procSocialloginGoogleOneTap' :
				// 알 수 없는 타입은 아래에서 unknown으로 기록
				$args->category = in_array($info->type, ['register', 'login', 'recheck'], true) ? $info->type : null;
				$args->service = $info->service ?? null;
				$args->result = $info->result ?? null;
				if (in_array($args->result, [self::RESULT_CANCEL, self::RESULT_ERROR], true))
				{
					$args->error_code = self::normalizeErrorCode($info->error_code ?? '');
				}

				if ($info->type == 'register')
				{
					$info->msg = $info->msg ?: lang('sns_connect_register_success');
					$args->content = sprintf(lang('sns_connect_exec_register'), $info->sns, Context::getLang($info->msg));
				}
				else if ($info->type == 'login')
				{
					$info->msg = $info->msg ?: lang('sns_connect_login_success');
					$args->content = sprintf(lang('sns_connect_exec_login'), $info->sns, Context::getLang($info->msg));
				}
				else if ($info->type == 'recheck')
				{
					$info->msg = $info->msg ?: lang('sns_connect_recheck_success');
					$args->content = sprintf(lang('sns_connect_exec_recheck'), $info->sns, Context::getLang($info->msg));
				}

				break;

			case 'delete_member' :
				// 여러 서비스가 연결되어 있을 수 있으므로 서비스는 비워 두고 내용에만 표시
				$args->category = 'delete_member';
				$args->result = self::RESULT_SUCCESS;

				if (!empty($info->nick_name))
				{
					$args->content = sprintf(lang('sns_connect_delete_member'), $info->member_srl, $info->nick_name, $info->service_id);
				}
				else
				{
					$args->content = sprintf(lang('sns_connect_auto_delete_member'), $info->member_srl, $info->service_id);
				}

				break;
		}

		if (empty($args->category))
		{
			$args->category = 'unknown';
			$args->content = sprintf('%s (act : %s)', Context::getLang('unknown'), $act);
		}

		$args->act = $act ?? '';
		$args->member_srl ??= Context::get('logged_info')->member_srl ?? 0;
		// 해당하지 않는 항목은 빈 문자열이 아니라 NULL로 저장
		foreach (['service', 'result', 'error_code'] as $key)
		{
			$args->$key = ($args->$key ?? '') === '' ? null : $args->$key;
		}

		executeQuery('sociallogin.insertLogRecord', $args);
	}
}
