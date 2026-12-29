<?php

namespace Rhymix\Modules\Sociallogin\Drivers;

abstract class Base
{
	protected static $_instances = [];
	protected $service;
	protected $profile;
	protected $token;
	protected $config;
	protected $driver;

	/**
	 * 마지막 API 요청의 오류. 관리자의 연결 테스트 화면에만 표시하며, 성공했으면 빈 문자열
	 */
	protected $lastError = '';

	/**
	 * 마지막 API 요청에서 SNS가 반환한 오류 코드. 없으면 빈 문자열
	 */
	protected $lastErrorCode = '';

	/**
	 * Get a singleton instance of a driver class.
	 */
	public static function getInstance()
	{
		if (!isset(self::$_instances[static::class]))
		{
			self::$_instances[static::class] = new static;
		}
		return self::$_instances[static::class];
	}
	
	/**
	 * Create a singleton instance.
	 * 
	 * sns_id 는 각 SNS 에서 넘어온 고유의 아이디.
	 */
	protected function __construct()
	{
		include_once \RX_BASEDIR . 'modules/sociallogin/vendor/autoload.php';

		$this->service = strtolower(class_basename($this));
		$this->profile = array(
			'sns_id'       => '',
			'email_address'    => '',
			'user_name'     => '',
			'profile_image'    => '',
			'url'      => '',
			'verified' => false,
			'etc'      => '',
		);
		$this->token = array(
			'access'  => '',
			'refresh' => '',
		);
		$this->config = \Rhymix\Modules\Sociallogin\Base::getConfig();
	}
	
	/**
	 * 로그인에 필요한 API 키가 모두 설정되어 있는지 확인 (외부 요청 없이 설정값만 검사)
	 */
	public function isConfigured(): bool
	{
		return !empty($this->config->{$this->service . '_client_id'}) && !empty($this->config->{$this->service . '_client_secret'});
	}

	/**
	 * 가짜 인증 코드로 토큰을 요청하여 저장된 API 키를 점검. 키가 틀리면 코드보다 키 오류가 먼저 반환되는 것을 이용
	 *
	 * @return string valid, invalid 또는 판단할 수 없으면 unknown. 자세한 원인은 getLastError()로 확인
	 */
	public function checkCredentials(): string
	{
		return 'unknown';
	}

	public function getLastError(): string
	{
		return $this->lastError;
	}

	/**
	 * API 응답에서 오류 내용을 기록
	 */
	protected function _recordError(\Psr\Http\Message\ResponseInterface $response): void
	{
		$status = $response->getStatusCode();
		$body = json_decode(strval($response->getBody()), true);
		$body = is_array($body) ? $body : [];
		if ($status >= 200 && $status < 300 && empty($body['error']))
		{
			$this->lastError = $this->lastErrorCode = '';
			return;
		}

		$codes = array_filter([$body['error_code'] ?? null, $body['error'] ?? null], 'is_string');
		$this->lastErrorCode = strval(reset($codes));

		$this->lastError = mb_substr(implode(' / ', array_filter([
			$body['error_code'] ?? null,
			$body['error'] ?? $body['title'] ?? null,
			$body['error_description'] ?? $body['msg'] ?? $body['message'] ?? $body['detail'] ?? null,
		], 'is_string')), 0, 300) ?: ($status ? 'HTTP ' . $status : 'connection error');
	}

	/**
	 * 인증 기록에 남길 결과와 오류 코드를 붙인 오류. 오류 코드로 쓸 수 없는 값이면 $default를 사용
	 */
	protected function _createError(string $message, $error_code, string $default = 'unknown_error'): \BaseObject
	{
		$output = new \BaseObject(-1, $message);
		$output->add('log_result', \Rhymix\Modules\Sociallogin\Base::RESULT_ERROR);
		$output->add('log_error_code', \Rhymix\Modules\Sociallogin\Base::normalizeErrorCode($error_code, $default));
		return $output;
	}

	/**
	 * 사용자가 SNS의 동의 화면에서 취소한 경우
	 */
	protected function _createCancel(string $message, string $error_code = 'access_denied'): \BaseObject
	{
		$output = $this->_createError($message, $error_code);
		$output->add('log_result', \Rhymix\Modules\Sociallogin\Base::RESULT_CANCEL);
		return $output;
	}

	/**
	 * 콜백에 포함된 취소 또는 오류를 변환. 오류가 없으면 null. 위조된 값을 기록하지 않도록 state를 확인한 후 호출해야 함
	 */
	protected function _getCallbackError(): ?\BaseObject
	{
		$error = \Context::get('error');
		if (!$error)
		{
			return null;
		}
		if ($error === 'access_denied')
		{
			return $this->_createCancel(lang('sociallogin.msg_' . $this->service . '_access_denied'));
		}

		$error_code = \Rhymix\Modules\Sociallogin\Base::normalizeErrorCode($error, 'provider_error');
		return $this->_createError(sprintf(lang('sociallogin.msg_' . $this->service . '_api_error'), $error_code), $error_code);
	}

	/**
	 * 키 점검 요청의 오류를 판정
	 */
	protected function _judgeCredentials(string $valid_pattern = '/\binvalid_grant\b/', string $invalid_pattern = '/\b(?:invalid|unauthorized)_client\b/'): string
	{
		if (preg_match($invalid_pattern, $this->lastError))
		{
			return 'invalid';
		}
		return preg_match($valid_pattern, $this->lastError) ? 'valid' : 'unknown';
	}

	/**
	 * @brief 인증 URL 생성 (SNS 로그인 URL)
	 */
	public function createAuthUrl(string $type = 'login'): string
	{
		return '';
	}

	/**
	 * @brief 인증 단계 (로그인 후 callback 처리) [실행 중단 에러를 출력할 수 있음]
	 */
	public function authenticate()
	{
		return new \BaseObject();
	}

	/**
	 * @brief 로딩 단계 (인증 후 프로필 처리) [실행 중단 에러를 출력할 수 있음]
	 */
	public function getSNSUserInfo()
	{
		return new \BaseObject();
	}

	/**
	 * @brief 토큰 파기 (SNS 해제 또는 회원 삭제시 실행)
	 */
	public function revokeToken(string $access_token = '')
	{
		
	}

	/**
	 * 저장된 회원의 SNS 정보로 토큰 파기
	 */
	public function revokeMemberToken(object $sns_info): void
	{
		$this->revokeToken(strval(\Rhymix\Modules\Sociallogin\Controllers\Connect::setAvailableAccessToken($this, $sns_info, false)['access']));
	}

	/**
	 * 탈퇴 또는 연결 해제한 회원의 SNS 연결 끊기
	 *
	 * 현재 세션에서 같은 SNS 계정으로 인증하고 받은 토큰이 있으면 우선 사용하고, 없으면 저장된 토큰을 사용
	 */
	public function disconnectMember(object $sns_info): void
	{
		// 관리자가 다른 회원을 삭제할 때 관리자 자신의 토큰이 파기되지 않도록 계정이 일치하는지 확인
		$auth_data = \Rhymix\Modules\Sociallogin\Base::getDriverAuthData($this->service);
		$sns_info = clone $sns_info;
		if (!empty($auth_data->token['access']) && strval($auth_data->profile['sns_id'] ?? '') === strval($sns_info->service_id))
		{
			$sns_info->access_token = $auth_data->token['access'];
			$sns_info->refresh_token = $auth_data->token['refresh'];
		}
		else
		{
			$sns_info->access_token = \Rhymix\Modules\Sociallogin\Models\Token::decrypt(strval($sns_info->access_token));
			$sns_info->refresh_token = \Rhymix\Modules\Sociallogin\Models\Token::decrypt(strval($sns_info->refresh_token));
		}
		if (!$sns_info->access_token && !$sns_info->refresh_token)
		{
			return;
		}

		$this->revokeMemberToken($sns_info);
	}

	/**
	 * @brief 토큰 새로고침 (로그인 지속이 되어 토큰 만료가 될 경우를 대비)
	 */
	public function refreshToken(string $refresh_token = ''): array
	{
		return [];
	}

	public function getProfileImage()
	{
		return false;
	}

	/**
	 * SNS가 이메일 주소의 인증을 보증하는지 여부. 인증 여부를 확인할 수 있는 서비스만 재정의
	 */
	public function isEmailVerified(): bool
	{
		return false;
	}
	
	/**
	 * @brief 프로필 확장 (가입시 추가 기입)
	 */
	public function getProfileExtend()
	{
		$extend = new \stdClass();
		$extend->signature = '';
		$extend->homepage = '';
		$extend->blog = '';
		$extend->birthday = '';
		$extend->gender = '';
		$extend->age = '';
		$extend->phone_number = '';
		$extend->user_name = '';

		return $extend;
	}

	public function getService()
	{
		return $this->service;
	}

	public function getSocial()
	{
		$serviceAccessData = \Rhymix\Modules\Sociallogin\Base::getDriverAuthData($this->service);
		
		return array(
			'service' => $this->service,
			'token'   => $serviceAccessData->token,
			'profile' => $serviceAccessData->profile,
		);
	}
}
