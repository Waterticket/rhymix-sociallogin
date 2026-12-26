<?php

namespace Rhymix\Modules\Sociallogin\Models;

use Context;
use Rhymix\Framework\Cache;
use Rhymix\Framework\Exception;
use Rhymix\Framework\HTTP;
use Rhymix\Framework\Security;
use Rhymix\Framework\Storage;
use Rhymix\Modules\Sociallogin\Base;

/**
 * OpenID Connect 제공자 설정
 *
 * 제공자는 $config->oidc_providers에 서비스 키(oidc, oidc_company 등)별로 저장하며, 서비스 키는 다른 SNS의 이름과 같은 용도로 사용
 */
class OidcProvider extends Base
{
	/**
	 * 서비스 키 형식 (sociallogin.service 컬럼에 맞춰 최대 20자)
	 */
	public const SERVICE_PATTERN = '/^oidc(?:_[a-z0-9][a-z0-9_-]{0,14})?$/D';

	/**
	 * 직접 지정할 수 있는 엔드포인트
	 */
	public const ENDPOINTS = ['authorization_endpoint', 'token_endpoint', 'userinfo_endpoint', 'jwks_uri', 'revocation_endpoint'];

	public const AUTH_METHODS = ['client_secret_basic', 'client_secret_post', 'none'];

	/**
	 * 제공자 설정의 기본값
	 */
	public const DEFAULTS = [
		'name' => '',
		'issuer' => '',
		'discovery_url' => '',
		'authorization_endpoint' => '',
		'token_endpoint' => '',
		'userinfo_endpoint' => '',
		'jwks_uri' => '',
		'revocation_endpoint' => '',
		'client_id' => '',
		'client_secret' => '',
		'token_endpoint_auth_method' => 'client_secret_basic',
		'use_pkce' => 'Y',
		'scopes' => 'openid profile email',
		'require_verified_email' => 'N',
		'icon_file' => '',
		'icon_url' => '',
		'bg_color' => '',
		'text_color' => '',
	];

	public const ICON_DIR = 'files/social/oidc/';
	public const ICON_MAX_SIZE = 1048576;
	public const DEFAULT_ICON = 'modules/sociallogin/views/img/openid.svg';

	/**
	 * 제공자 정보와 서명키의 캐시 유효 시간 (초). 폐기된 서명키를 오래 신뢰하지 않도록 서명키는 짧게 보관
	 */
	public const DISCOVERY_CACHE_TTL = 3600;
	public const JWKS_CACHE_TTL = 600;

	/**
	 * 등록된 제공자 목록 (서비스 키 => 설정)
	 *
	 * @return array<string, object>
	 */
	public static function getList(?object $config = null): array
	{
		$list = [];
		foreach (($config ?? self::getConfig())->oidc_providers ?? [] as $service => $provider)
		{
			if (self::isValidKey($service))
			{
				$list[$service] = (object)((array)$provider + self::DEFAULTS);
			}
		}
		return $list;
	}

	public static function getProvider(string $service): ?object
	{
		return self::getList()[$service] ?? null;
	}

	public static function isValidKey($service): bool
	{
		return is_string($service) && preg_match(self::SERVICE_PATTERN, $service);
	}

	/**
	 * 모듈 설정에 제공자를 추가하거나 교체. 다른 제공자는 그대로 유지하며, 설정 저장은 호출한 쪽에서 처리
	 */
	public static function setProvider(object $config, string $service, object $provider): void
	{
		if (!self::isValidKey($service))
		{
			throw new \Rhymix\Framework\Exceptions\InvalidRequest;
		}
		$config->oidc_providers = array_merge($config->oidc_providers ?? [], [$service => (array)$provider]);
	}

	/**
	 * 모듈 설정에서 제공자를 제거. 설정 저장과 아이콘 파일 삭제는 호출한 쪽에서 처리
	 */
	public static function removeProvider(object $config, string $service): void
	{
		$config->oidc_providers = array_diff_key($config->oidc_providers ?? [], [$service => true]);
	}

	/**
	 * 입력값을 검증하여 저장할 제공자 설정을 생성
	 *
	 * client_secret이 비어 있으면 기존 값을 유지하고, clear_client_secret이 Y이면 제거함. 업로드한 아이콘은 storeIcon()으로 별도 처리
	 */
	public static function normalize(array $input, ?object $current = null): object
	{
		$input = array_map('trim', array_filter($input, 'is_string'));
		$provider = (object)array_merge(self::DEFAULTS, array_intersect_key($input, self::DEFAULTS));
		$provider->icon_file = $current->icon_file ?? '';
		$provider->name = mb_substr(preg_replace('/\pC+/u', '', $provider->name) ?? '', 0, 40);

		foreach (array_merge(['issuer', 'discovery_url'], self::ENDPOINTS) as $name)
		{
			if ($provider->{$name} !== '' && !self::isValidUrl($provider->{$name}))
			{
				throw new Exception(sprintf(lang('sociallogin.msg_oidc_invalid_url'), $name));
			}
		}

		// 아이콘 주소는 https 또는 사이트 내부의 절대 경로만 허용
		if ($provider->icon_url !== '' && !preg_match('~^/(?!/)[^\s\x00-\x1f\x7f"\'<>\\\\]*$~D', $provider->icon_url) && !(stripos($provider->icon_url, 'https://') === 0 && self::isValidUrl($provider->icon_url)))
		{
			throw new Exception('sociallogin.msg_oidc_invalid_icon_url');
		}

		foreach (['bg_color', 'text_color'] as $name)
		{
			if ($provider->{$name} !== '' && !preg_match('/^#[0-9a-f]{6}$/iD', $provider->{$name}))
			{
				throw new Exception('sociallogin.msg_oidc_invalid_color');
			}
		}

		if (!in_array($provider->token_endpoint_auth_method, self::AUTH_METHODS, true))
		{
			throw new \Rhymix\Framework\Exceptions\InvalidRequest;
		}

		// 클라이언트 시크릿이 없는 공개 클라이언트는 PKCE가 유일한 방어 수단이므로 끌 수 없음
		$provider->use_pkce = $provider->use_pkce === 'Y' || $provider->token_endpoint_auth_method === 'none' ? 'Y' : 'N';
		$provider->require_verified_email = $provider->require_verified_email === 'Y' ? 'Y' : 'N';
		$provider->scopes = implode(' ', array_unique(array_merge(['openid'], preg_split('/[\s,]+/', $provider->scopes, -1, PREG_SPLIT_NO_EMPTY))));

		// 클라이언트 시크릿은 암호화하여 저장. 사이트에 암호화 키가 없으면 암호화가 의미 없으므로 구분자만 붙여 그대로 저장
		if (($input['clear_client_secret'] ?? '') === 'Y')
		{
			$provider->client_secret = '';
		}
		elseif ($provider->client_secret === '')
		{
			$provider->client_secret = $current->client_secret ?? '';
		}
		else
		{
			$provider->client_secret = config('crypto.encryption_key') ? 'enc:' . Security::encrypt($provider->client_secret) : 'raw:' . $provider->client_secret;
		}

		return $provider;
	}

	/**
	 * 저장된 클라이언트 시크릿의 원래 값
	 */
	public static function getClientSecret(object $provider): string
	{
		if (!str_starts_with($provider->client_secret, 'enc:'))
		{
			return preg_replace('/^raw:/', '', $provider->client_secret);
		}

		$secret = config('crypto.encryption_key') ? Security::decrypt(substr($provider->client_secret, 4)) : false;
		if ($secret === false)
		{
			// 사이트의 암호화 키가 바뀐 경우
			throw new Exception('sociallogin.msg_oidc_secret_error');
		}
		return $secret;
	}

	/**
	 * 외부 요청이나 링크에 사용할 수 있는 주소인지 확인. 같은 서버나 내부망의 제공자도 연결할 수 있도록 호스트는 제한하지 않음
	 */
	public static function isValidUrl($url): bool
	{
		if (!is_string($url) || !preg_match('!^https?://[^\s\x00-\x1f\x7f"\'<>\\\\#]+$!iD', $url))
		{
			return false;
		}
		return !empty(parse_url($url, PHP_URL_HOST));
	}

	/**
	 * 업로드한 아이콘을 검증하고 저장. SVG는 스크립트를 포함할 수 있으므로 허용하지 않음
	 *
	 * @return string 저장된 파일의 상대 경로
	 */
	public static function storeIcon(array $file): string
	{
		$extension = [IMAGETYPE_PNG => 'png', IMAGETYPE_JPEG => 'jpg', IMAGETYPE_WEBP => 'webp', IMAGETYPE_GIF => 'gif'][@getimagesize($file['tmp_name'])[2] ?? 0] ?? null;
		if (!$extension || filesize($file['tmp_name']) > self::ICON_MAX_SIZE || !in_array(mime_content_type($file['tmp_name']), ['image/png', 'image/jpeg', 'image/webp', 'image/gif'], true))
		{
			throw new Exception('sociallogin.msg_oidc_invalid_icon_file');
		}

		$path = self::ICON_DIR . Security::getRandom(32, 'hex') . '.' . $extension;
		if (!Storage::isDirectory(RX_BASEDIR . self::ICON_DIR) && !Storage::createDirectory(RX_BASEDIR . self::ICON_DIR) || !Storage::moveUploadedFile($file['tmp_name'], RX_BASEDIR . $path))
		{
			throw new Exception('sociallogin.msg_oidc_icon_save_failed');
		}
		return $path;
	}

	public static function deleteIcon(string $path): void
	{
		if (preg_match('!^' . self::ICON_DIR . '[0-9a-f]{32}\.(?:png|jpg|webp|gif)$!D', $path) && Storage::exists(RX_BASEDIR . $path))
		{
			Storage::delete(RX_BASEDIR . $path);
		}
	}

	/**
	 * 화면에 표시할 이름, 아이콘, 버튼 색상. 등록된 제공자가 아니면 null
	 */
	public static function getDisplay(string $service): ?object
	{
		$provider = self::getProvider($service);
		if (!$provider)
		{
			return null;
		}

		return (object)[
			'title' => self::getServiceName($service),
			'icon_url' => $provider->icon_file !== '' ? RX_BASEURL . $provider->icon_file : ($provider->icon_url ?: RX_BASEURL . self::DEFAULT_ICON),
			'is_default_icon' => $provider->icon_file === '' && $provider->icon_url === '',
			'bg_color' => $provider->bg_color,
			'text_color' => $provider->text_color,
		];
	}

	/**
	 * 제공자별 버튼 색상을 화면에 적용. CSP에서 인라인 스타일을 막아도 동작하도록 CSS 파일을 만들어 불러옴
	 */
	public static function loadStylesheet(): void
	{
		$css = '';
		foreach (self::getList() as $service => $provider)
		{
			$rule = ($provider->bg_color ? "background:{$provider->bg_color};box-shadow:none;" : '') . ($provider->text_color ? "color:{$provider->text_color};" : '');
			if ($rule)
			{
				$css .= ".sl-modern a.sl-login-{$service},.sl-modern .sl-item .sl-icon-{$service},.sociallogin_{$service} a.loginBtn{{$rule}}\n";
			}
		}
		if ($css === '')
		{
			return;
		}

		$path = 'files/cache/sociallogin/oidc-' . substr(hash('sha256', $css), 0, 16) . '.css';
		if (!Storage::exists(RX_BASEDIR . $path))
		{
			Storage::write(RX_BASEDIR . $path, $css);
		}
		Context::loadFile(['./' . $path]);
	}

	/**
	 * 발급자 주소로 제공자 정보 주소를 구함. 발급자 대신 제공자 정보 주소를 바로 입력한 경우에는 그대로 사용
	 */
	public static function getDiscoveryUrl(string $issuer, string $discovery_url = ''): string
	{
		if ($discovery_url !== '')
		{
			return $discovery_url;
		}
		return self::_isDiscoveryUrl($issuer) ? $issuer : rtrim($issuer, '/') . '/.well-known/openid-configuration';
	}

	/**
	 * 제공자 정보를 가져옴
	 */
	public static function discover(string $url, bool $refresh = false): array
	{
		$cache_key = 'sociallogin:oidc:discovery:' . hash('sha256', $url);
		$metadata = $refresh ? null : Cache::get($cache_key);
		if (is_array($metadata))
		{
			return $metadata;
		}

		if (!self::isValidUrl($url))
		{
			throw new Exception('sociallogin.msg_oidc_discovery_failed');
		}
		$metadata = self::request($url)['body'] ?? [];

		// 지원하지 않는 엔드포인트를 null이나 빈 값으로 표시하는 제공자가 있으므로 없는 것으로 처리
		$metadata = array_filter(array_intersect_key($metadata, array_flip(array_merge(['issuer'], self::ENDPOINTS))), function($value) {
			return $value !== null && $value !== '';
		});
		foreach ($metadata + ['issuer' => null, 'authorization_endpoint' => null, 'token_endpoint' => null, 'jwks_uri' => null] as $value)
		{
			if (!self::isValidUrl($value))
			{
				throw new Exception('sociallogin.msg_oidc_discovery_failed');
			}
		}

		Cache::set($cache_key, $metadata, self::DISCOVERY_CACHE_TTL, true);
		return $metadata;
	}

	/**
	 * 로그인에 사용할 발급자와 엔드포인트. 직접 지정한 엔드포인트가 우선하며, 제공되지 않는 엔드포인트는 빈 문자열
	 */
	public static function getMetadata(object $provider): array
	{
		// 필수 엔드포인트를 모두 직접 지정했다면 제공자 정보를 조회하지 않음. 발급자에 제공자 정보 주소를 입력했다면 실제 발급자를 알 수 없으므로 조회
		if ($provider->discovery_url === '' && $provider->issuer !== '' && !self::_isDiscoveryUrl($provider->issuer) && $provider->authorization_endpoint !== '' && $provider->token_endpoint !== '' && $provider->jwks_uri !== '')
		{
			$metadata = ['issuer' => $provider->issuer];
		}
		else
		{
			$metadata = self::discover(self::getDiscoveryUrl($provider->issuer, $provider->discovery_url));
			if ($provider->issuer !== '' && !self::_isDiscoveryUrl($provider->issuer) && rtrim($provider->issuer, '/') !== rtrim($metadata['issuer'], '/'))
			{
				throw new Exception('sociallogin.msg_oidc_issuer_mismatch');
			}
		}

		foreach (self::ENDPOINTS as $name)
		{
			$metadata[$name] = $provider->{$name} ?: ($metadata[$name] ?? '');
		}
		return $metadata;
	}

	/**
	 * 제공자의 서명키 목록
	 */
	public static function getJwks(string $url, bool $refresh = false): array
	{
		$cache_key = 'sociallogin:oidc:jwks:' . hash('sha256', $url);
		$keys = $refresh ? null : Cache::get($cache_key);
		if (!is_array($keys))
		{
			$keys = self::request($url)['body']['keys'] ?? null;
			if (!is_array($keys))
			{
				throw new Exception('sociallogin.msg_oidc_jwks_failed');
			}
			$keys = array_values(array_filter($keys, 'is_array'));
			Cache::set($cache_key, $keys, self::JWKS_CACHE_TTL, true);
		}
		return $keys;
	}

	/**
	 * 제공자에 요청
	 *
	 * @return array{status: int, body: ?array} body는 JSON 객체가 아니면 null
	 */
	public static function request(string $url, string $method = 'GET', array $data = [], array $headers = []): array
	{
		// 토큰이나 클라이언트 시크릿을 보내는 요청은 다른 주소로 전달되지 않도록 하고, 공개 정보도 https에서 http로는 이동하지 않음
		$response = HTTP::request($url, $method, $data, $headers + ['Accept' => 'application/json'], [], [
			'timeout' => 5,
			'allow_redirects' => $data || $headers ? false : ['max' => 3, 'protocols' => stripos($url, 'https://') === 0 ? ['https'] : ['http', 'https']],
		]);
		$body = json_decode(strval($response->getBody()), true);

		return ['status' => $response->getStatusCode(), 'body' => is_array($body) ? $body : null];
	}

	/**
	 * 짧은 주소를 사용하지 않는 oidcserver처럼 발급자 주소에서 유추할 수 없는 제공자 정보 주소인지 확인
	 */
	protected static function _isDiscoveryUrl(string $url): bool
	{
		return str_contains($url, '/.well-known/') || str_contains($url, '?');
	}
}
