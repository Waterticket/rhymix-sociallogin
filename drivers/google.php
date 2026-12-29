<?php

namespace Rhymix\Modules\Sociallogin\Drivers;

use Rhymix\Modules\Sociallogin\Models\IdToken;

class Google extends Base
{
	const GOOGLE_AUTH_URI = 'https://accounts.google.com/o/oauth2/v2/auth';
	const GOOGLE_OAUTH2_URI = 'https://oauth2.googleapis.com/';
	const GOOGLE_USERINFO_URI = 'https://openidconnect.googleapis.com/v1/userinfo';
	const GOOGLE_JWKS_URI = 'https://www.googleapis.com/oauth2/v3/certs';
	const GOOGLE_ISSUERS = ['https://accounts.google.com', 'accounts.google.com'];

	public function checkCredentials(): string
	{
		$this->requestAPI('token', [
			'code'          => 'sociallogin-credential-check',
			'grant_type'    => 'authorization_code',
			'client_id'     => $this->config->google_client_id,
			'client_secret' => $this->config->google_client_secret,
			'redirect_uri'  => getNotEncodedFullUrl('', 'module', 'sociallogin', 'act', 'procSocialloginCallback', 'service', 'google'),
		]);

		return $this->_judgeCredentials();
	}

	/**
	 * @brief Auth 로그인 링크를 생성
	 * @param string $type
	 * @return string
	 */
	public function createAuthUrl(string $type = 'login'): string
	{
		// 요청 파라미터
		$params = array(
			'scope'         => 'openid email profile',
			'access_type'   => 'offline',
			'response_type' => 'code',
			'client_id'     => $this->config->google_client_id,
			'redirect_uri'  => getNotEncodedFullUrl('', 'module', 'sociallogin', 'act', 'procSocialloginCallback', 'service', 'google'),
			'state'         => $_SESSION['sociallogin_auth']['state'],
		);

		return self::GOOGLE_AUTH_URI . '?' . http_build_query($params, '', '&');
	}

	/**
	 * @brief 인증 단계 (로그인 후 callback 처리) [실행 중단 에러를 출력할 수 있음]
	 * @return \BaseObject|void
	 */
	function authenticate()
	{
		// 위변조 체크
		if (\Context::get('state') !== $_SESSION['sociallogin_auth']['state'])
		{
			return $this->_createError('msg_invalid_request', 'invalid_state');
		}

		// 사용자가 동의를 취소했거나 Google에서 오류를 반환한 경우
		if ($error = $this->_getCallbackError())
		{
			return $error;
		}

		if (!\Context::get('code'))
		{
			return $this->_createError('msg_invalid_request', 'invalid_request');
		}

		// API 요청 : 엑세스 토큰
		$token = $this->requestAPI('token', array(
			'code'          => \Context::get('code'),
			'grant_type'    => 'authorization_code',
			'client_id'     => $this->config->google_client_id,
			'client_secret' => $this->config->google_client_secret,
			'redirect_uri'  => getNotEncodedFullUrl('', 'module', 'sociallogin', 'act', 'procSocialloginCallback', 'service', 'google'),
		));

		if (empty($token['access_token']))
		{
			return $this->_createError('msg_errer_api_connect', $this->lastErrorCode, 'token_error');
		}

		// 토큰 삽입
		$accessValue['access'] = $token['access_token'];
		$accessValue['refresh'] = $token['refresh_token'] ?? null;

		\Rhymix\Modules\Sociallogin\Base::setDriverAuthData('google', 'token', $accessValue);

		return new \BaseObject();
	}

	/**
	 * Google One Tap에서 받은 ID 토큰을 검증하고 프로필을 저장
	 *
	 * 액세스 토큰은 발급되지 않으므로, 기존에 저장된 토큰을 유지하도록 null로 지정
	 */
	public function authenticateOneTap(string $credential, string $nonce): \BaseObject
	{
		try
		{
			$claims = IdToken::verify($credential, $this->config->google_client_id, self::GOOGLE_ISSUERS, self::GOOGLE_JWKS_URI, $nonce);
		}
		catch (\Throwable $e)
		{
			return $this->_createError('sociallogin.msg_google_one_tap_failed', 'google_one_tap_failed');
		}

		\Rhymix\Modules\Sociallogin\Base::setDriverAuthData('google', 'token', ['access' => null, 'refresh' => null]);
		$this->_setProfile($claims);

		return new \BaseObject();
	}

	/**
	 * @brief 인증 후 프로필을 가져옴.
	 * @return \BaseObject
	 */
	function getSNSUserInfo()
	{
		// 토큰 체크
		$serviceAccessData = \Rhymix\Modules\Sociallogin\Base::getDriverAuthData('google');
		if (!$serviceAccessData->token['access'])
		{
			return $this->_createError('msg_errer_api_connect', 'token_error');
		}

		// API 요청 : 프로필
		$profile = $this->requestAPI(self::GOOGLE_USERINFO_URI, array(), $serviceAccessData->token['access']);

		// 프로필 데이터가 없다면 오류
		if (empty($profile['sub']))
		{
			return $this->_createError('msg_errer_api_connect', $this->lastErrorCode, 'profile_error');
		}

		$this->_setProfile($profile);

		return new \BaseObject();
	}

	/**
	 * UserInfo 응답 또는 ID 토큰의 클레임을 프로필로 저장
	 */
	protected function _setProfile(array $profile): void
	{
		// 이메일 주소
		if (!empty($profile['email']))
		{
			$profileValue['email_address'] = $profile['email'];
			$profileValue['email_verified'] = in_array($profile['email_verified'] ?? null, [true, 'true'], true);
		}

		// ID, 이름, 프로필 이미지 (이름과 이미지는 제공되지 않을 수 있음)
		$profileValue['sns_id'] = $profile['sub'];
		$profileValue['user_name'] = ($profile['name'] ?? '') ?: 'Google User';
		$profileValue['profile_image'] = $profile['picture'] ?? '';

		\Rhymix\Modules\Sociallogin\Base::setDriverAuthData('google', 'profile', $profileValue);
	}

	/**
	 * @brief 토큰 파기 (SNS 해제 또는 회원 삭제시 실행)
	 */
	function revokeToken(string $access_token = '')
	{
		// 토큰 체크 (다른 회원의 연결을 해제할 때 현재 세션의 토큰이 파기되지 않도록 전달받은 값만 사용)
		if (!$access_token)
		{
			return;
		}

		// API 요청 : 토큰 파기
		$this->requestAPI('revoke', array(
			'token' => $access_token,
		));
	}

	/**
	 * @brief 토큰 새로고침 (로그인 지속이 되어 토큰 만료가 될 경우를 대비)
	 */
	function refreshToken(string $refresh_token = ''): array
	{
		// 토큰 체크
		if (!$refresh_token)
		{
			return [];
		}

		// API 요청 : 토큰 새로고침
		$token = $this->requestAPI('token', array(
			'refresh_token' => $refresh_token,
			'grant_type'    => 'refresh_token',
			'client_id'     => $this->config->google_client_id,
			'client_secret' => $this->config->google_client_secret,
		));

		// 새로고침 된 토큰 삽입
		$returnTokenData = [];
		$returnTokenData['access'] = $token['access_token'] ?? '';

		return $returnTokenData;
	}

	public function isEmailVerified(): bool
	{
		return \Rhymix\Modules\Sociallogin\Base::getDriverAuthData('google')->profile['email_verified'] ?? false;
	}

	function getProfileImage()
	{
		return \Rhymix\Modules\Sociallogin\Base::getDriverAuthData('google')->profile['profile_image'];
	}

	/**
	 * @param $url
	 * @param array $post
	 * @return mixed
	 */
	function requestAPI($url, $post = array(), $authorization = null, $delete = null)
	{
		// 콘텐츠 타입이 설정되어 있을 경우 정상적으로 api통신이 되지 않아 지정하지 않고 요청
		$response = \Rhymix\Framework\HTTP::request(in_array($url, array(
			'token',
			'revoke'
		)) ? self::GOOGLE_OAUTH2_URI . $url : $url, empty($post) ? 'GET' : 'POST', $post, $authorization ? ['Authorization' => 'Bearer ' . $authorization] : [], [], ['timeout' => 3]);
		$this->_recordError($response);

		return $response->getStatusCode() === 200 ? json_decode(strval($response->getBody()), true) : null;
	}
}
