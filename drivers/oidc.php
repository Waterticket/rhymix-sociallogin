<?php

namespace Rhymix\Modules\Sociallogin\Drivers;

use BaseObject;
use Context;
use Firebase\JWT\JWK;
use Firebase\JWT\JWT;
use Rhymix\Framework\Exception;
use Rhymix\Framework\Filters\IpFilter;
use Rhymix\Framework\Security;
use Rhymix\Modules\Sociallogin\Base as SocialloginBase;
use Rhymix\Modules\Sociallogin\Models\OidcProvider;

/**
 * OpenID Connect (Authorization Code Flow)
 *
 * 하나의 클래스로 여러 제공자를 처리하므로 제공자마다 별도의 인스턴스를 사용
 */
class Oidc extends Base
{
	/**
	 * 허용하는 서명 알고리즘과 키 종류. none과 대칭키(HS*)는 허용하지 않으며, PS*는 phpseclib이 없어 지원하지 않음
	 */
	public const SIGNING_ALGORITHMS = [
		'RS256' => 'RSA',
		'RS384' => 'RSA',
		'RS512' => 'RSA',
		'ES256' => 'EC',
		'ES384' => 'EC',
		'ES256K' => 'EC',
		'EdDSA' => 'OKP',
	];

	/**
	 * 서버 간 시간 차이 허용 범위 (초)
	 */
	public const LEEWAY = 60;

	/**
	 * @var object 제공자 설정
	 */
	protected $provider;

	/**
	 * @var array 검증을 마친 ID 토큰의 클레임
	 */
	protected $claims = [];

	public static function getInstance()
	{
		return self::getProviderInstance('oidc');
	}

	/**
	 * 서비스 키에 해당하는 제공자의 인스턴스
	 */
	public static function getProviderInstance(string $service): self
	{
		if (!isset(self::$_instances[$service]))
		{
			$instance = new self;
			$instance->service = $service;
			$instance->provider = OidcProvider::getProvider($service) ?? throw new \Rhymix\Framework\Exceptions\InvalidRequest;
			self::$_instances[$service] = $instance;
		}
		return self::$_instances[$service];
	}

	/**
	 * 공개 클라이언트(none)는 시크릿이 필요 없으며, 발급자나 제공자 정보 주소 중 하나는 있어야 함
	 */
	public function isConfigured(): bool
	{
		return $this->provider->client_id !== ''
			&& ($this->provider->client_secret !== '' || $this->provider->token_endpoint_auth_method === 'none')
			&& ($this->provider->issuer !== '' || $this->provider->discovery_url !== '');
	}

	/**
	 * 제공자 정보와 서명키를 조회할 수 있는지 확인한 후 클라이언트 키를 점검
	 */
	public function checkCredentials(): string
	{
		$this->lastError = '';
		try
		{
			OidcProvider::getJwks(OidcProvider::getMetadata($this->provider)['jwks_uri'], true);
		}
		catch (\Throwable $e)
		{
			$this->lastError = $e instanceof Exception ? lang($e->getMessage()) : 'discovery';
			return 'invalid';
		}

		try
		{
			$this->requestToken([
				'grant_type'    => 'authorization_code',
				'code'          => 'sociallogin-credential-check',
				'redirect_uri'  => $this->getRedirectUri(),
				'code_verifier' => str_repeat('sociallogin', 4),
			]);
		}
		catch (\Throwable $e)
		{
			$this->lastError = $e instanceof Exception ? lang($e->getMessage()) : 'token';
		}

		return $this->_judgeCredentials();
	}

	/**
	 * @brief 인증 URL 생성
	 */
	public function createAuthUrl(string $type = 'login'): string
	{
		$endpoint = OidcProvider::getMetadata($this->provider)['authorization_endpoint'];

		// ID 토큰이 이 세션의 요청으로 발급된 것인지 확인하기 위한 값 (oidcserver는 120자까지 허용)
		$_SESSION['sociallogin_auth']['nonce'] = Security::getRandom(64, 'alnum');

		// refresh 토큰은 보관할 때만 필요하므로, offline_access는 제공자 설정과 관계없이 토큰 저장 여부에 따라 요청
		$scopes = array_diff(explode(' ', $this->provider->scopes), ['offline_access']);
		if (SocialloginBase::getConfig()->store_token === 'Y')
		{
			$scopes[] = 'offline_access';
		}

		$params = [
			'response_type' => 'code',
			'client_id'     => $this->provider->client_id,
			'redirect_uri'  => $this->getRedirectUri(),
			'scope'         => implode(' ', $scopes),
			'state'         => $_SESSION['sociallogin_auth']['state'],
			'nonce'         => $_SESSION['sociallogin_auth']['nonce'],
		];

		// PKCE : 원본 값은 세션에만 보관하고 해시만 전송. 다른 서비스로 로그인하다 남은 값은 제거
		unset($_SESSION['sociallogin_auth']['code_verifier']);
		if ($this->provider->use_pkce === 'Y')
		{
			$_SESSION['sociallogin_auth']['code_verifier'] = Security::getRandom(64, 'alnum');
			$params['code_challenge'] = JWT::urlsafeB64Encode(hash('sha256', $_SESSION['sociallogin_auth']['code_verifier'], true));
			$params['code_challenge_method'] = 'S256';
		}

		return $endpoint . (strpos($endpoint, '?') === false ? '?' : '&') . http_build_query($params, '', '&', PHP_QUERY_RFC3986);
	}

	/**
	 * @brief 인증 단계 (로그인 후 callback 처리)
	 */
	public function authenticate()
	{
		// GET으로 받은 값은 코어에서 HTML 이스케이프하므로 원래 값으로 되돌림
		$response = [];
		foreach (['state', 'code', 'iss', 'error'] as $name)
		{
			$value = Context::get($name);
			$response[$name] = is_string($value) ? htmlspecialchars_decode($value, ENT_QUOTES) : '';
		}

		// 위변조 체크
		$auth = $_SESSION['sociallogin_auth'];
		if (empty($auth['state']) || empty($auth['nonce']) || !hash_equals($auth['state'], $response['state']))
		{
			return new BaseObject(-1, 'msg_invalid_request');
		}

		if ($response['error'] === 'access_denied')
		{
			return new BaseObject(-1, 'sociallogin.msg_oidc_access_denied');
		}

		try
		{
			if ($response['error'] !== '' || $response['code'] === '')
			{
				throw new Exception(self::_getErrorCode($response['error'], 'code'));
			}

			// 다른 제공자의 응답이 섞이는 것을 방지 (RFC 9207)
			$metadata = OidcProvider::getMetadata($this->provider);
			if ($response['iss'] !== '' && $response['iss'] !== $metadata['issuer'])
			{
				throw new Exception('iss');
			}

			$token = $this->requestToken(array_filter([
				'grant_type'    => 'authorization_code',
				'code'          => $response['code'],
				'redirect_uri'  => $this->getRedirectUri(),
				'code_verifier' => $auth['code_verifier'] ?? null,
			]));
			if (!is_string($token['id_token'] ?? null))
			{
				throw new Exception('id_token');
			}

			$this->claims = $this->verifyIdToken($token['id_token'], $token['access_token'], $metadata, $auth['nonce']);
		}
		catch (\Throwable $e)
		{
			return $this->_fail($e);
		}

		SocialloginBase::setDriverAuthData($this->service, 'token', [
			'access' => $token['access_token'],
			'refresh' => is_string($token['refresh_token'] ?? null) ? $token['refresh_token'] : '',
		]);

		return new BaseObject();
	}

	/**
	 * ID 토큰을 검증하고 클레임을 반환 (OIDC Core 3.1.3.7)
	 *
	 * @param array $metadata OidcProvider::getMetadata()의 결과
	 */
	public function verifyIdToken(string $id_token, string $access_token, array $metadata, string $nonce): array
	{
		$header = JWT::jsonDecode(JWT::urlsafeB64Decode(explode('.', $id_token)[0]));
		$alg = $header->alg ?? null;
		if (!is_string($alg) || !isset(self::SIGNING_ALGORITHMS[$alg]))
		{
			throw new Exception('id_token_alg');
		}

		// 서명키가 교체되었을 수 있으므로 캐시된 키로 검증할 수 없으면 한 번만 새로 받아서 다시 시도
		$claims = null;
		$leeway = JWT::$leeway;
		JWT::$leeway = self::LEEWAY;
		try
		{
			foreach ([false, true] as $refresh)
			{
				$keys = array_values(array_filter(OidcProvider::getJwks($metadata['jwks_uri'], $refresh), function($key) use($header, $alg) {
					return ($key['kty'] ?? null) === self::SIGNING_ALGORITHMS[$alg]
						&& ($key['use'] ?? 'sig') === 'sig'
						&& ($key['alg'] ?? $alg) === $alg
						&& (!isset($header->kid) || ($key['kid'] ?? null) === $header->kid);
				}));

				// kid가 없는 토큰은 사용할 수 있는 키가 하나뿐일 때만 검증 가능
				if (count($keys) !== 1)
				{
					continue;
				}

				try
				{
					$claims = json_decode(json_encode(JWT::decode($id_token, array_values(JWK::parseKeySet(['keys' => $keys], $alg))[0])), true);
					break;
				}
				catch (\Firebase\JWT\SignatureInvalidException $e)
				{
					if ($refresh)
					{
						throw $e;
					}
				}
			}
		}
		finally
		{
			JWT::$leeway = $leeway;
		}
		if (!$claims)
		{
			throw new Exception('id_token_key');
		}

		if (($claims['iss'] ?? null) !== $metadata['issuer'])
		{
			throw new Exception('id_token_iss');
		}

		$audiences = (array)($claims['aud'] ?? []);
		if (!in_array($this->provider->client_id, $audiences, true) || ((count($audiences) > 1 || isset($claims['azp'])) && ($claims['azp'] ?? null) !== $this->provider->client_id))
		{
			throw new Exception('id_token_aud');
		}

		// 만료 여부는 라이브러리에서 검증하지만, exp가 없거나 nbf가 있으면서 iat가 미래인 토큰은 통과시키므로 직접 확인
		if (!isset($claims['exp']) || !is_numeric($claims['iat'] ?? null) || intval($claims['iat']) > time() + self::LEEWAY)
		{
			throw new Exception('id_token_exp');
		}

		if ($nonce === '' || !is_string($claims['nonce'] ?? null) || !hash_equals($nonce, $claims['nonce']))
		{
			throw new Exception('id_token_nonce');
		}

		if (!is_string($claims['sub'] ?? null) || trim($claims['sub']) === '' || strlen($claims['sub']) > 255)
		{
			throw new Exception('id_token_sub');
		}

		if (isset($claims['at_hash']))
		{
			$hash = hash('sha' . (preg_match('/256|384/', $alg, $matches) ? $matches[0] : '512'), $access_token, true);
			if (!is_string($claims['at_hash']) || !hash_equals(JWT::urlsafeB64Encode(substr($hash, 0, intdiv(strlen($hash), 2))), $claims['at_hash']))
			{
				throw new Exception('id_token_at_hash');
			}
		}

		return $claims;
	}

	/**
	 * @brief 인증 후 프로필을 가져옴
	 */
	public function getSNSUserInfo()
	{
		$access_token = SocialloginBase::getDriverAuthData($this->service)->token['access'] ?? '';
		if (!$this->claims || !$access_token)
		{
			return new BaseObject(-1, 'msg_errer_api_connect');
		}

		// 제공자가 차단한 계정을 걸러낼 수 있도록 UserInfo 조회에 실패하면 로그인을 중단
		$claims = $this->claims;
		try
		{
			$endpoint = OidcProvider::getMetadata($this->provider)['userinfo_endpoint'];
			if ($endpoint !== '')
			{
				$response = OidcProvider::request($endpoint, 'GET', [], ['Authorization' => 'Bearer ' . $access_token]);
				if ($response['status'] !== 200 || !is_string($response['body']['sub'] ?? null) || !hash_equals($claims['sub'], $response['body']['sub']))
				{
					throw new Exception('userinfo');
				}

				// 이메일과 인증 여부는 반드시 같은 출처의 값을 사용하고, 발급자는 검증을 마친 ID 토큰의 값을 유지
				if (array_key_exists('email', $response['body']))
				{
					unset($claims['email_verified']);
				}
				else
				{
					unset($response['body']['email_verified']);
				}
				$claims = array_merge($claims, $response['body'], ['iss' => $claims['iss']]);
			}
		}
		catch (\Throwable $e)
		{
			return $this->_fail($e);
		}

		// 문자열이 아니거나 저장할 수 없는 길이의 값은 사용하지 않음
		$claims = array_filter($claims, function($value) {
			return is_bool($value) || (is_string($value) && trim($value) !== '');
		});
		$urls = array_filter($claims, function($value) {
			return OidcProvider::isValidUrl($value) && strlen($value) <= 250;
		});
		$email = $claims['email'] ?? '';
		$email_verified = in_array($claims['email_verified'] ?? null, [true, 'true'], true);
		if (!filter_var($email, FILTER_VALIDATE_EMAIL) || strlen($email) > 250 || ($this->provider->require_verified_email === 'Y' && !$email_verified))
		{
			$email = '';
		}

		SocialloginBase::setDriverAuthData($this->service, 'profile', [
			'sns_id' => $claims['sub'],
			'email_address' => $email,
			'email_verified' => $email !== '' && $email_verified,
			'user_name' => mb_substr(trim(preg_replace('/\pC+/u', '', strval($claims['name'] ?? $claims['nickname'] ?? $claims['preferred_username'] ?? '')) ?? ''), 0, 40) ?: mb_substr(SocialloginBase::getServiceName($this->service), 0, 35) . ' User',
			'profile_image' => self::_isPublicUrl($urls['picture'] ?? '') ? $urls['picture'] : '',
			'url' => $urls['website'] ?? $urls['profile'] ?? '',
			'etc' => array_intersect_key($claims, array_flip(['website', 'birthdate', 'gender'])),
		]);

		return new BaseObject();
	}

	public function isEmailVerified(): bool
	{
		return SocialloginBase::getDriverAuthData($this->service)->profile['email_verified'] ?? false;
	}

	/**
	 * @brief 토큰 파기. 제공자 오류로 회원 탈퇴와 연결 해제가 중단되지 않도록 기록만 남김
	 */
	public function revokeToken(string $access_token = '')
	{
		// 방금 발급받은 토큰을 되돌리는 경우 refresh 토큰이 남지 않도록 우선 파기
		$session_token = SocialloginBase::getDriverAuthData($this->service)->token ?? [];
		if ($access_token === '' || $access_token === ($session_token['access'] ?? ''))
		{
			$access_token = ($session_token['refresh'] ?? '') ?: $access_token;
		}
		if ($access_token === '')
		{
			return;
		}

		try
		{
			$endpoint = OidcProvider::getMetadata($this->provider)['revocation_endpoint'];
			if ($endpoint === '')
			{
				return;
			}

			[$params, $headers] = $this->getClientAuth();
			$status = OidcProvider::request($endpoint, 'POST', ['token' => $access_token] + $params, $headers)['status'];
			if ($status !== 200)
			{
				throw new Exception('HTTP ' . $status);
			}
		}
		catch (\Throwable $e)
		{
			trigger_error('OIDC token revocation failed (' . $this->service . '): ' . $e->getMessage(), E_USER_WARNING);
		}
	}

	/**
	 * 저장된 refresh 토큰을 새로고침하지 않고 바로 파기
	 */
	public function revokeMemberToken(object $sns_info): void
	{
		$this->revokeToken(strval($sns_info->refresh_token ?: $sns_info->access_token));
	}

	/**
	 * @brief 토큰 새로고침
	 */
	public function refreshToken(string $refresh_token = ''): array
	{
		if ($refresh_token === '')
		{
			return [];
		}

		try
		{
			$token = $this->requestToken([
				'grant_type'    => 'refresh_token',
				'refresh_token' => $refresh_token,
			]);
		}
		catch (\Throwable $e)
		{
			trigger_error('OIDC token refresh failed (' . $this->service . '): ' . $e->getMessage(), E_USER_WARNING);
			return [];
		}

		return [
			'access' => $token['access_token'],
			'refresh' => is_string($token['refresh_token'] ?? null) ? $token['refresh_token'] : '',
		];
	}

	/**
	 * @brief 프로필 확장 (가입시 추가 기입)
	 */
	public function getProfileExtend()
	{
		$extend = parent::getProfileExtend();
		$claims = SocialloginBase::getDriverAuthData($this->service)->profile['etc'] ?? [];

		if (OidcProvider::isValidUrl($claims['website'] ?? null))
		{
			$extend->homepage = $claims['website'];
		}

		// 출생연도를 공개하지 않은 경우(0000-MM-DD 또는 연도만 제공)에는 입력하지 않음
		if (preg_match('/^([12]\d{3})-(\d{2})-(\d{2})$/D', strval($claims['birthdate'] ?? ''), $matches) && checkdate(intval($matches[2]), intval($matches[3]), intval($matches[1])))
		{
			$extend->birthday = $matches[1] . $matches[2] . $matches[3];
		}

		$extend->gender = is_string($claims['gender'] ?? null) ? $claims['gender'] : '';

		return $extend;
	}

	public function getProfileImage()
	{
		return SocialloginBase::getDriverAuthData($this->service)->profile['profile_image'] ?? '';
	}

	/**
	 * 제공자에 등록하는 콜백 주소. 인증 요청과 토큰 요청에서 같은 값을 사용해야 함
	 */
	public function getRedirectUri(): string
	{
		return getNotEncodedFullUrl('', 'module', 'sociallogin', 'act', 'procSocialloginCallback', 'service', $this->service);
	}

	/**
	 * 클라이언트 인증 정보. 한 요청에 두 가지 인증 방식을 함께 보내면 거부되므로 설정된 방식의 값만 반환 (RFC 6749 2.3)
	 *
	 * @return array{0: array, 1: array} [본문에 추가할 값, 헤더]
	 */
	public function getClientAuth(): array
	{
		if ($this->provider->token_endpoint_auth_method === 'none')
		{
			return [['client_id' => $this->provider->client_id], []];
		}

		$secret = OidcProvider::getClientSecret($this->provider);
		if ($this->provider->token_endpoint_auth_method === 'client_secret_post')
		{
			return [['client_id' => $this->provider->client_id, 'client_secret' => $secret], []];
		}
		return [[], ['Authorization' => 'Basic ' . base64_encode(urlencode($this->provider->client_id) . ':' . urlencode($secret))]];
	}

	/**
	 * @brief 토큰 발급 및 새로고침 요청
	 */
	protected function requestToken(array $params): array
	{
		[$auth_params, $headers] = $this->getClientAuth();
		$response = OidcProvider::request(OidcProvider::getMetadata($this->provider)['token_endpoint'], 'POST', $params + $auth_params, $headers);
		$token = $response['body'] ?? [];
		if ($response['status'] !== 200 || empty($token['access_token']) || !is_string($token['access_token']) || strcasecmp(strval($token['token_type'] ?? 'Bearer'), 'Bearer') !== 0)
		{
			throw new Exception(self::_getErrorCode($token['error'] ?? null, 'token'));
		}
		return $token;
	}

	/**
	 * 사용자가 바꿀 수 있는 주소를 서버에서 내려받을 때 내부망에 접근하지 않도록, 호스트의 모든 IP가 공인 IP인지 확인
	 */
	protected static function _isPublicUrl(string $url): bool
	{
		$parts = parse_url($url);
		if (!in_array(strtolower($parts['scheme'] ?? ''), ['http', 'https'], true) || empty($parts['host']) || isset($parts['user']) || isset($parts['pass']))
		{
			return false;
		}

		$host = trim($parts['host'], '[]');
		$ips = filter_var($host, FILTER_VALIDATE_IP) ? [$host] : array_merge(gethostbynamel($host) ?: [], array_column(@dns_get_record($host, DNS_AAAA) ?: [], 'ipv6'));
		foreach ($ips as $ip)
		{
			// IPv4 주소를 담은 IPv6 주소(::ffff:127.0.0.1 등)와 통신사 공유 대역 등은 PHP 8.1의 filter_var()가 걸러내지 못하므로 직접 차단
			if (str_starts_with(inet_pton($ip), str_repeat("\0", 10)) || IpFilter::inRanges($ip, ['100.64.0.0/10', '192.0.0.0/24', '198.18.0.0/15']))
			{
				return false;
			}
			if (!filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE | (defined('FILTER_FLAG_GLOBAL_RANGE') ? FILTER_FLAG_GLOBAL_RANGE : 0)))
			{
				return false;
			}
		}
		return count($ips) > 0;
	}

	/**
	 * 제공자가 보낸 오류 코드를 화면에 표시할 수 있는 형태로 변환
	 */
	protected static function _getErrorCode($error, string $default): string
	{
		return (is_string($error) ? substr(preg_replace('/[^a-zA-Z0-9_]/', '', $error), 0, 40) : '') ?: $default;
	}

	/**
	 * 자세한 원인은 서버에만 기록하고 사용자에게는 간단한 오류 코드만 표시
	 */
	protected function _fail(\Throwable $e): BaseObject
	{
		trigger_error('OIDC login failed (' . $this->service . '): ' . $e->getMessage(), E_USER_WARNING);

		return new BaseObject(-1, sprintf(lang('sociallogin.msg_oidc_api_error'), $e instanceof Exception ? (str_starts_with($e->getMessage(), 'sociallogin.') ? lang($e->getMessage()) : $e->getMessage()) : 'id_token'));
	}
}
