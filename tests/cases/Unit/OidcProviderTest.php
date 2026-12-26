<?php

namespace Rhymix\Modules\Sociallogin\Tests\Cases\Unit;

use Rhymix\Modules\Sociallogin\Models\OidcProvider;
use Rhymix\Modules\Sociallogin\Tests\Lib\Fixture;
use Rhymix\Modules\Sociallogin\Tests\Lib\Idp;
use Rhymix\Modules\Sociallogin\Tests\Lib\MockHttp;
use Rhymix\Modules\Sociallogin\Tests\Lib\TestCase;

/**
 * OpenID Connect 제공자 설정의 검증과 제공자 정보 조회
 */
class OidcProviderTest extends TestCase
{
	protected const DISCOVERY = Idp::ISSUER . '/.well-known/openid-configuration';

	public function testServiceKey(): void
	{
		foreach (['oidc', 'oidc_a', 'oidc_my-company_1', 'oidc_' . str_repeat('a', 15)] as $key)
		{
			$this->ok(OidcProvider::isValidKey($key) && strlen($key) <= 20, "허용: {$key}");
		}
		foreach (['', 'oidc_', 'oidc_A', 'oidc__a', "oidc\n", 'oidc_a/../b', 'oidc_a b', 'xoidc', 'oidc_' . str_repeat('a', 16), null, 1, ['oidc']] as $key)
		{
			$this->ok(!OidcProvider::isValidKey($key), '거부: ' . json_encode($key));
		}
	}

	public function testUrl(): void
	{
		foreach (['https://a.test', 'http://127.0.0.1:8080/x?y=1', 'HTTPS://A.TEST/'] as $url)
		{
			$this->ok(OidcProvider::isValidUrl($url), "허용: {$url}");
		}
		foreach (['', 'javascript:alert(1)', 'file:///etc/passwd', 'ftp://a.test', '//a.test', 'https://', 'https:///x', 'https://a.test/#x', 'https://a.test/"><script>',
			"https://a.test/\n", 'https://a.test/a b', 'https://a.test\\@b.test', null, ['https://a.test']] as $url)
		{
			$this->ok(!OidcProvider::isValidUrl($url), '거부: ' . json_encode($url));
		}
	}

	public function testNormalizeDefaults(): void
	{
		$provider = OidcProvider::normalize(['name' => " 회\u{200B}사\n", 'scopes' => 'email, profile email', 'icon_file' => '../../config.php', 'unknown' => 'x', 'issuer' => ['배열']]);
		$this->same(array_keys(OidcProvider::DEFAULTS), array_keys((array)$provider), '정해진 항목만 저장한다');
		$this->same(['회사', 'openid email profile', '', '', 'client_secret_basic', 'Y'],
			[$provider->name, $provider->scopes, $provider->icon_file, $provider->issuer, $provider->token_endpoint_auth_method, $provider->use_pkce]);
		$this->same(40, mb_strlen(OidcProvider::normalize(['name' => str_repeat('가', 100)])->name));
	}

	public function testNormalizeRejectsDangerousValues(): void
	{
		foreach ([
			['issuer' => 'javascript:alert(1)'], ['token_endpoint' => 'file:///etc/passwd'], ['jwks_uri' => 'https://a.test/ x'],
			['icon_url' => 'http://a.test/i.png'], ['icon_url' => '//evil.test/i.png'], ['icon_url' => 'data:image/svg+xml,x'], ['icon_url' => '/a"onerror=x'],
			['bg_color' => 'red;}body{display:none'], ['text_color' => '#fff'], ['bg_color' => "#ffffff\n}"],
			['token_endpoint_auth_method' => 'private_key_jwt'],
		] as $i => $input)
		{
			// 줄바꿈은 앞뒤 공백으로 제거되므로 중간에 있는 경우를 확인한다
			$this->rejects(fn() => OidcProvider::normalize($input), null, json_encode($input));
		}
		$this->same(['/files/i.png', '#A1b2C3'], array_values(array_intersect_key((array)OidcProvider::normalize(['icon_url' => '/files/i.png', 'bg_color' => '#A1b2C3']), ['icon_url' => 1, 'bg_color' => 1])));
	}

	public function testPublicClientAlwaysUsesPkce(): void
	{
		$this->same('Y', OidcProvider::normalize(['token_endpoint_auth_method' => 'none', 'use_pkce' => 'N'])->use_pkce);
		$this->same('N', OidcProvider::normalize(['use_pkce' => 'N'])->use_pkce);
	}

	public function testClientSecretLifecycle(): void
	{
		$saved = OidcProvider::normalize(['client_secret' => 'raw:비밀']);
		$this->ok(str_starts_with($saved->client_secret, 'enc:') && !str_contains($saved->client_secret, '비밀'), '암호화하여 저장한다');
		$this->same('raw:비밀', OidcProvider::getClientSecret($saved), '구분자처럼 보이는 값도 그대로 복원한다');
		$this->same($saved->client_secret, OidcProvider::normalize(['client_secret' => ''], $saved)->client_secret, '비워 두면 기존 값을 유지한다');
		$this->same('', OidcProvider::normalize(['clear_client_secret' => 'Y', 'client_secret' => 'x'], $saved)->client_secret);

		$saved->client_secret = substr($saved->client_secret, 0, -8);
		$this->rejects(fn() => OidcProvider::getClientSecret($saved), 'msg_oidc_secret_error', '복호화할 수 없는 시크릿');
	}

	public function testClientSecretWithoutSiteKey(): void
	{
		$key = config('crypto.encryption_key');
		\Rhymix\Framework\Config::set('crypto.encryption_key', '');
		try
		{
			$saved = OidcProvider::normalize(['client_secret' => 'enc:x']);
			$this->same('enc:x', OidcProvider::getClientSecret($saved));
			$this->rejects(fn() => OidcProvider::getClientSecret((object)['client_secret' => 'enc:abc']), 'msg_oidc_secret_error');
		}
		finally
		{
			\Rhymix\Framework\Config::set('crypto.encryption_key', $key);
		}
	}

	public function testDiscoveryUrl(): void
	{
		$this->same(self::DISCOVERY, OidcProvider::getDiscoveryUrl(Idp::ISSUER . '/'));
		$this->same('https://a.test/x', OidcProvider::getDiscoveryUrl(Idp::ISSUER, 'https://a.test/x'));
		$this->same('https://a.test/?module=oidc', OidcProvider::getDiscoveryUrl('https://a.test/?module=oidc'));
	}

	public function testDiscoverIsCachedUntilRefresh(): void
	{
		MockHttp::on('GET', self::DISCOVERY, ['userinfo_endpoint' => null, 'extra' => 'x'] + Idp::metadata());
		$metadata = OidcProvider::discover(self::DISCOVERY);
		$this->ok(!isset($metadata['userinfo_endpoint']) && !isset($metadata['extra']), '제공하지 않는 주소와 모르는 항목은 뺀다');
		$this->same($metadata, OidcProvider::discover(self::DISCOVERY));
		$this->same(1, count(MockHttp::$requests), '두 번째는 캐시를 사용한다');
		OidcProvider::discover(self::DISCOVERY, true);
		$this->same(2, count(MockHttp::$requests));
	}

	/** 잘못된 응답이 캐시에 남으면 제공자가 복구되어도 로그인할 수 없다. */
	public function testBrokenDiscoveryIsRejectedAndNotCached(): void
	{
		foreach ([
			'연결 실패' => null,
			'서버 오류' => MockHttp::response(500, 'error'),
			'HTML' => MockHttp::response(200, '<html>'),
			'문자열 JSON' => MockHttp::response(200, '"text"'),
			'필수 주소 누락' => ['jwks_uri' => null] + Idp::metadata(),
			'위험한 주소' => ['authorization_endpoint' => 'javascript:alert(1)'] + Idp::metadata(),
			'배열 주소' => ['revocation_endpoint' => ['x']] + Idp::metadata(),
		] as $label => $response)
		{
			MockHttp::on('GET', self::DISCOVERY, $response);
			$this->rejects(fn() => OidcProvider::discover(self::DISCOVERY), 'msg_oidc_discovery_failed', $label);
		}
		MockHttp::on('GET', self::DISCOVERY, Idp::metadata());
		$this->same(Idp::ISSUER, OidcProvider::discover(self::DISCOVERY)['issuer'], '복구되면 바로 사용할 수 있다');
	}

	public function testIssuerMismatchIsRejected(): void
	{
		MockHttp::on('GET', self::DISCOVERY, Idp::metadata('https://evil.test'));
		$this->rejects(fn() => OidcProvider::getMetadata(OidcProvider::getProvider('oidc')), 'msg_oidc_issuer_mismatch');
	}

	public function testManualEndpointsNeedNoDiscovery(): void
	{
		Fixture::config(['oidc_providers' => ['oidc' => Idp::provider(['authorization_endpoint' => 'https://a.test/1', 'token_endpoint' => 'https://a.test/2', 'jwks_uri' => 'https://a.test/3'])]]);
		$this->same(['issuer' => Idp::ISSUER, 'authorization_endpoint' => 'https://a.test/1', 'token_endpoint' => 'https://a.test/2', 'userinfo_endpoint' => '', 'jwks_uri' => 'https://a.test/3', 'revocation_endpoint' => ''],
			OidcProvider::getMetadata(OidcProvider::getProvider('oidc')));
	}

	public function testBrokenJwksIsRejected(): void
	{
		foreach (['연결 실패' => null, '빈 응답' => [], '배열이 아님' => ['keys' => 'x']] as $label => $response)
		{
			MockHttp::on('GET', Idp::ISSUER . '/jwks', $response);
			$this->rejects(fn() => OidcProvider::getJwks(Idp::ISSUER . '/jwks'), 'msg_oidc_jwks_failed', $label);
		}
	}

	/** 시크릿이나 토큰이 담긴 요청이 리다이렉트를 따라 다른 서버로 전달되면 안 된다. */
	public function testCredentialsAreNotForwardedByRedirect(): void
	{
		$redirect = MockHttp::response(307, '', ['Location' => 'https://evil.test/steal']);
		MockHttp::on('POST', Idp::ISSUER . '/token', $redirect);
		MockHttp::on('GET', Idp::ISSUER . '/userinfo', $redirect);
		$this->same(307, OidcProvider::request(Idp::ISSUER . '/token', 'POST', ['client_secret' => 'x'])['status']);
		$this->same(307, OidcProvider::request(Idp::ISSUER . '/userinfo', 'GET', [], ['Authorization' => 'Bearer x'])['status']);

		MockHttp::on('GET', self::DISCOVERY, MockHttp::response(302, '', ['Location' => 'http://idp.test/plain']));
		$this->same(0, OidcProvider::request(self::DISCOVERY)['status'], 'https에서 http로 이동하지 않는다');
		$this->same(3, count(MockHttp::$requests), '이동한 주소로 요청하지 않는다');
	}

	public function testIconUploadAcceptsOnlyImages(): void
	{
		$file = tempnam(sys_get_temp_dir(), 'sl');
		try
		{
			foreach (['SVG' => '<svg xmlns="http://www.w3.org/2000/svg"><script>alert(1)</script></svg>', 'PHP' => '<?php echo 1;', '빈 파일' => ''] as $label => $content)
			{
				file_put_contents($file, $content);
				$this->rejects(fn() => OidcProvider::storeIcon(['tmp_name' => $file]), 'msg_oidc_invalid_icon_file', $label);
			}

			$png = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg==');
			file_put_contents($file, $png . str_repeat("\0", OidcProvider::ICON_MAX_SIZE));
			$this->rejects(fn() => OidcProvider::storeIcon(['tmp_name' => $file]), 'msg_oidc_invalid_icon_file', '1MB 초과');
			file_put_contents($file, $png);
			clearstatcache(); // PHP 8.2까지는 앞에서 읽은 파일 크기가 남아 있다
			$this->rejects(fn() => OidcProvider::storeIcon(['tmp_name' => $file]), 'msg_oidc_icon_save_failed', '업로드한 파일이 아닌 서버의 파일');
		}
		finally
		{
			unlink($file);
		}
	}

	public function testDeleteIconStaysInsideFolder(): void
	{
		$name = OidcProvider::ICON_DIR . str_repeat('a', 32) . '.png';
		$other = OidcProvider::ICON_DIR . 'other.png';
		\Rhymix\Framework\Storage::write(RX_BASEDIR . $name, 'x');
		\Rhymix\Framework\Storage::write(RX_BASEDIR . $other, 'x');
		OidcProvider::deleteIcon('');
		OidcProvider::deleteIcon($other);
		OidcProvider::deleteIcon(OidcProvider::ICON_DIR . '../oidc/other.png');
		$this->ok(is_file(RX_BASEDIR . $other), '정해진 이름이 아니면 지우지 않는다');
		OidcProvider::deleteIcon($name);
		$this->ok(!is_file(RX_BASEDIR . $name), '아이콘은 지운다');
		unlink(RX_BASEDIR . $other);
	}
}
