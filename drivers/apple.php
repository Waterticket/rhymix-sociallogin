<?php

namespace Rhymix\Modules\Sociallogin\Drivers;

class Apple extends Base
{
	/**
	 * Apple이 POST로 보낸 인증 결과를 보관하는 시간 (초). 인증 코드의 유효 시간과 같음
	 */
	const RESPONSE_LIFETIME = 300;

	const ISSUER = 'https://appleid.apple.com';
	const JWKS_URI = 'https://appleid.apple.com/auth/keys';

	public $oProvider = null;
	public $token = null;
	protected $user = null;

	function getProvider()
	{
		// need setting to 60.
		if(\Firebase\JWT\JWT::$leeway === 0)
		{
			\Firebase\JWT\JWT::$leeway = 60;
		}

		if(!$this->oProvider)
		{
			$provider = new \League\OAuth2\Client\Provider\Apple([
				'clientId' => $this->config->apple_client_id, // com.snsdstagram.apps
				'teamId' => $this->config->apple_team_id,
				'keyFileId' => $this->config->apple_file_key,
				'keyFilePath' => $this->config->apple_file_path,
				'redirectUri' => getNotEncodedFullUrl('', 'module', 'sociallogin', 'act', 'procSocialloginCallback','service','apple'),
				'timeout' => 5,
			]);

			$this->oProvider = $provider;
		}

		return $this->oProvider;
	}

	/**
	 * Apple은 클라이언트 시크릿 대신 팀 ID, 키 ID와 업로드한 키 파일을 사용
	 */
	public function isConfigured(): bool
	{
		return !empty($this->config->apple_client_id) && !empty($this->config->apple_team_id) && !empty($this->config->apple_file_key)
			&& !empty($this->config->apple_file_path) && is_file($this->config->apple_file_path);
	}

	/**
	 * Apple은 실제 인증 코드와 형식이 다르면 키가 틀려도 invalid_grant를 반환하므로, 같은 형식의 가짜 코드로 점검
	 */
	public function checkCredentials(): string
	{
		$this->lastError = '';
		try
		{
			$this->getProvider()->getAccessToken('authorization_code', ['code' => 'c' . str_repeat('0', 31) . '.0.aaaa.' . str_repeat('A', 22)]);
		}
		catch (\DomainException | \InvalidArgumentException $e)
		{
			// 키 파일을 읽거나 서명할 수 없는 경우
			$this->lastError = $e->getMessage();
			return 'invalid';
		}
		catch (\Throwable $e)
		{
			$this->lastError = $e->getMessage();
		}

		return $this->_judgeCredentials();
	}

	/**
	 * @brief 인증 URL 생성
	 */
	function createAuthUrl(string $type = 'login'): string
	{
		$provider = $this->getProvider();

		// ID 토큰이 이 세션의 요청으로 발급된 것인지 확인하기 위한 값
		$_SESSION['sociallogin_auth']['nonce'] = \Rhymix\Framework\Security::getRandom(64);

		$options = [
			'state' => $_SESSION['sociallogin_auth']['state'],
			'nonce' => $_SESSION['sociallogin_auth']['nonce'],
			'scope' => "name email",
		];

		$authUrl = $provider->getAuthorizationUrl($options);

		return $authUrl;
	}

	/**
	 * Apple이 POST로 보낸 인증 결과를 잠시 보관하고 같은 주소로 GET 이동
	 *
	 * 다른 사이트에서 온 POST에는 SameSite=Lax 세션 쿠키가 없으므로, 쿠키가 전송되는 GET 요청에서 state를 검증하고 로그인을 처리함
	 */
	public function relayResponse(): void
	{
		$response = [];
		foreach (['code' => 4096, 'state' => 4096, 'user' => 4096, 'error' => 100] as $name => $max_length)
		{
			$value = $_POST[$name] ?? '';
			if (!is_string($value) || strlen($value) > $max_length)
			{
				throw new \Rhymix\Framework\Exceptions\InvalidRequest;
			}
			$response[$name] = $value;
		}

		$key = \Rhymix\Framework\Security::getRandom(32);
		if ($response['state'] === '' || !\Rhymix\Framework\Cache::set(self::_getResponseCacheKey($key), $response, self::RESPONSE_LIFETIME, true))
		{
			throw new \Rhymix\Framework\Exceptions\InvalidRequest;
		}

		\Context::redirect(getNotEncodedFullUrl('', 'module', 'sociallogin', 'act', 'procSocialloginCallback', 'service', 'apple', 'response_key', $key), 303);

		// 쿠키 없이 들어온 요청에 새로 만들어진 세션이 브라우저의 기존 세션과 로그인 상태 쿠키를 덮어쓰지 않도록 함
		if (!isset($_COOKIE[session_name()]))
		{
			if (session_status() === PHP_SESSION_ACTIVE)
			{
				session_destroy();
			}
			header_remove('Set-Cookie');
		}
		exit;
	}

	/**
	 * @brief 코드인증
	 */
	function authenticate()
	{
		// 보관한 인증 결과는 한 번만 사용
		$cacheKey = self::_getResponseCacheKey(strval(\Context::get('response_key')));
		$response = \Rhymix\Framework\Cache::get($cacheKey);
		\Rhymix\Framework\Cache::delete($cacheKey);

		// 위변조 체크
		$auth = $_SESSION['sociallogin_auth'];
		if (empty($response['state']) || empty($auth['nonce']) || !hash_equals($auth['state'], $response['state']))
		{
			return $this->_createError('msg_invalid_request', 'invalid_state');
		}

		// 사용자가 로그인을 취소했거나 Apple에서 오류를 반환한 경우
		$error = $response['error'] ?? '';
		if ($error === 'user_cancelled_authorize')
		{
			return $this->_createCancel(lang('sociallogin.msg_apple_access_denied'), $error);
		}
		if ($error !== '')
		{
			$error_code = \Rhymix\Modules\Sociallogin\Base::normalizeErrorCode($error, 'provider_error');
			return $this->_createError(sprintf(lang('sociallogin.msg_apple_api_error'), $error_code), $error_code);
		}

		if ($response['code'] === '')
		{
			return $this->_createError('msg_invalid_request', 'invalid_request');
		}

		try
		{
			$token = $this->getProvider()->getAccessToken('authorization_code', [
				'code' => $response['code'],
			]);
		}
		catch (\Throwable $e)
		{
			$this->lastErrorCode = '';
			if ($e instanceof \League\OAuth2\Client\Provider\Exception\IdentityProviderException && $e->getResponseBody() instanceof \Psr\Http\Message\ResponseInterface)
			{
				$this->_recordError($e->getResponseBody());
			}
			$this->lastError = mb_substr($e->getMessage(), 0, 300);
			return $this->_createError('msg_errer_api_connect', $this->lastErrorCode, 'token_error');
		}

		// ID 토큰 재사용 체크 (서명, iss, aud, exp는 라이브러리에서 검증)
		$nonce = $token->getTokenPayload()['nonce'] ?? null;
		if (!is_string($nonce) || !hash_equals($auth['nonce'], $nonce))
		{
			return $this->_createError('msg_invalid_request', 'id_token_nonce');
		}

		\Rhymix\Modules\Sociallogin\Base::setDriverAuthData('apple', 'token', [
			'access' => $token->getToken(),
			'refresh' => $token->getRefreshToken(),
		]);

		$this->token = $token;
		$this->user = json_decode($response['user'], true);

		return new \BaseObject();
	}

	function getSNSUserInfo()
	{
		// 인증하기 전에는 기본값(배열)이 들어 있음
		if (!is_object($this->token))
		{
			return $this->_createError('msg_errer_api_connect', 'token_error');
		}

		$id = $this->token->getResourceOwnerId();
		$email = $this->token->getEmail();

		// 이름은 최초 승인 때만 전달되므로 가입을 다시 시도할 때를 위해 세션에 보관
		$name = [];
		foreach (['firstName', 'lastName'] as $key)
		{
			$name[$key] = is_string($this->user['name'][$key] ?? null) ? trim($this->user['name'][$key]) : '';
		}
		// 한글 이름은 성을 앞에 붙임
		if (preg_match('/^[\p{Hangul} ]+$/u', implode('', $name)))
		{
			$name = [$name['lastName'] . $name['firstName']];
		}
		$userName = trim(implode(' ', $name)) ?: ($_SESSION['social_apple_name'][$id] ?? '');
		if ($userName !== '')
		{
			$_SESSION['social_apple_name'] = [$id => $userName];
		}

		$profileValue['sns_id'] = $id;
		$profileValue['user_name'] = $userName ?: 'Apple User';

		if ($email)
		{
			$profileValue['email_address'] = $email;
		}

		\Rhymix\Modules\Sociallogin\Base::setDriverAuthData('apple', 'profile', $profileValue);

		return new \BaseObject();
	}

	/**
	 * @brief 토큰파기 (access 토큰과 refresh 토큰 모두 가능)
	 */
	function revokeToken(string $access_token = '')
	{
		if (!$access_token)
		{
			return;
		}

		// Apple 서버 오류나 설정 누락으로 회원 탈퇴와 연결 해제가 중단되지 않도록 기록만 남김
		try
		{
			$this->getProvider()->revokeAccessToken($access_token);
		}
		catch (\Throwable $e)
		{
			trigger_error('Apple token revocation failed: ' . $e->getMessage(), E_USER_WARNING);
		}
	}

	/**
	 * access 토큰은 1시간 후 만료되므로 저장된 refresh 토큰을 직접 파기
	 */
	public function revokeMemberToken(object $sns_info): void
	{
		$this->revokeToken(strval($sns_info->refresh_token ?: $sns_info->access_token));
	}

	/**
	 * Apple 계정 변경 알림(server-to-server notification)의 서명을 검증하고 이벤트를 반환
	 *
	 * @return object{type: string, sub: string, email: string, time: int}
	 */
	public function parseNotification(string $payload): object
	{
		$claims = \Rhymix\Modules\Sociallogin\Models\IdToken::decode($payload, self::JWKS_URI);

		// 알림 주소는 App ID에 등록하므로 aud가 Services ID가 아니라 App ID일 수 있음
		$audiences = array_filter([$this->config->apple_client_id ?? '', $this->config->apple_app_id ?? '']);
		if (($claims['iss'] ?? null) !== self::ISSUER || !in_array($claims['aud'] ?? null, $audiences, true))
		{
			throw new \Rhymix\Framework\Exceptions\InvalidRequest;
		}

		// 문서의 예시는 객체이지만 JSON 문자열로 전달되는 경우도 처리
		$event = $claims['events'] ?? null;
		$event = is_string($event) ? json_decode($event, true) : $event;
		$time = $event['event_time'] ?? $claims['iat'] ?? null;
		if (!is_string($event['type'] ?? null) || !is_string($event['sub'] ?? null) || $event['sub'] === '' || !is_numeric($time))
		{
			throw new \Rhymix\Framework\Exceptions\InvalidRequest;
		}

		// 밀리초 단위로 전달되면 초 단위로 변환
		return (object)['type' => $event['type'], 'sub' => $event['sub'], 'email' => is_string($event['email'] ?? null) ? $event['email'] : '', 'time' => intval($time > 100000000000 ? $time / 1000 : $time)];
	}

	private static function _getResponseCacheKey(string $key): string
	{
		return 'sociallogin:apple_response:' . $key;
	}

	/**
	 * 라이브러리가 인증된 이메일만 반환하므로 이메일이 있으면 인증된 것으로 판단
	 */
	public function isEmailVerified(): bool
	{
		return !empty(\Rhymix\Modules\Sociallogin\Base::getDriverAuthData('apple')->profile['email_address']);
	}

	function getProfileImage()
	{
		return \Rhymix\Modules\Sociallogin\Base::getDriverAuthData('apple')->profile['profile_image'];
	}

	function requestAPI($request_url, $post_data = array(), $authorization = null, $delete = false)
	{
	}
}
