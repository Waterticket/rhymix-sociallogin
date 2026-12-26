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
		if (!empty($auth_data->token['access']) && strval($auth_data->profile['sns_id'] ?? '') === strval($sns_info->service_id))
		{
			$sns_info = clone $sns_info;
			$sns_info->access_token = $auth_data->token['access'];
			$sns_info->refresh_token = $auth_data->token['refresh'];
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
