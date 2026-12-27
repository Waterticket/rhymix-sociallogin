<?php

namespace Rhymix\Modules\Sociallogin\Models;

use Rhymix\Framework\Security;
use Rhymix\Modules\Sociallogin\Base;

/**
 * 관리자가 서비스 설정 화면에서 추가하는 로그인 서비스
 *
 * 기본 서비스는 한 번씩만, OpenID Connect는 여러 개 등록할 수 있음. 사용 여부는 $config->sns_services에 따로 저장
 */
class Service extends Base
{
	/**
	 * OpenID Connect를 새로 추가할 때 서비스 키 대신 사용하는 값
	 */
	public const NEW_OIDC = 'new_oidc';

	/**
	 * 전체 매뉴얼 주소
	 */
	public const MANUAL_INDEX_URL = 'https://github.com/Waterticket/rhymix-sociallogin-docs/blob/main/README.md';

	/**
	 * 추가 화면에 표시할 등록 매뉴얼 주소. 비어 있으면 매뉴얼 버튼을 표시하지 않음
	 */
	public const MANUAL_URLS = [
		'google' => 'https://github.com/Waterticket/rhymix-sociallogin-docs/blob/main/services/google.md',
		'naver' => 'https://github.com/Waterticket/rhymix-sociallogin-docs/blob/main/services/naver.md',
		'kakao' => 'https://github.com/Waterticket/rhymix-sociallogin-docs/blob/main/services/kakao.md',
		'twitter' => 'https://github.com/Waterticket/rhymix-sociallogin-docs/blob/main/services/x.md',
		'apple' => 'https://github.com/Waterticket/rhymix-sociallogin-docs/blob/main/services/apple.md',
		'oidc' => 'https://github.com/Waterticket/rhymix-sociallogin-docs/blob/main/services/openid-connect.md',
	];

	/**
	 * API 키를 발급받는 곳
	 */
	public const CONSOLE_URLS = [
		'google' => 'https://console.cloud.google.com/auth/clients',
		'naver' => 'https://developers.naver.com/',
		'kakao' => 'https://developers.kakao.com/console/app',
		'twitter' => 'https://console.x.com/',
		'apple' => 'https://developer.apple.com/account/resources/identifiers/list',
	];

	/**
	 * 기본 서비스의 입력 항목. $config에는 {서비스}_{항목} 이름으로 저장하고, 단계(step)별로 나누어 입력
	 */
	public const FIELDS = [
		'google' => [
			'client_id' => ['label' => 'Client ID', 'step' => 'key'],
			'client_secret' => ['label' => 'Client Secret', 'step' => 'key', 'secret' => true],
		],
		'naver' => [
			'client_id' => ['label' => 'Client ID', 'step' => 'key'],
			'client_secret' => ['label' => 'Client Secret', 'step' => 'key', 'secret' => true],
		],
		'kakao' => [
			'client_id' => ['label' => 'REST API Key', 'step' => 'key'],
			'client_secret' => ['label' => 'Client Secret', 'step' => 'key', 'secret' => true, 'optional' => true],
		],
		'twitter' => [
			'client_id' => ['label' => 'Client ID', 'step' => 'key'],
			'client_secret' => ['label' => 'Client Secret', 'step' => 'key', 'secret' => true],
		],
		'apple' => [
			'client_id' => ['label' => 'Client ID (Services ID)', 'step' => 'key'],
			'app_id' => ['label' => 'App ID (Bundle ID)', 'step' => 'key', 'optional' => true],
			'team_id' => ['label' => 'Team ID', 'step' => 'key'],
			'file_key' => ['label' => 'File key (Key ID)', 'step' => 'file'],
		],
	];

	/**
	 * OpenID Connect의 입력 단계
	 */
	public const OIDC_STEPS = ['oidc_basic', 'oidc_issuer', 'oidc_client', 'oidc_scope', 'oidc_button'];

	/**
	 * 기본 서비스의 입력 단계
	 */
	public static function getSteps(string $service): array
	{
		return array_values(array_unique(array_merge(['register'], array_column(self::FIELDS[$service], 'step'))));
	}

	/**
	 * 추가된 서비스인지 확인. 예전 설정에서 키 없이 사용하도록 선택한 서비스도 화면에서 끌 수 있도록 포함
	 */
	public static function isRegistered(string $service): bool
	{
		$config = self::getConfig();
		if (!isset(self::FIELDS[$service]))
		{
			return OidcProvider::getProvider($service) !== null;
		}

		foreach (self::FIELDS[$service] as $name => $field)
		{
			if (!empty($config->{$service . '_' . $name}))
			{
				return true;
			}
		}
		return in_array($service, $config->sns_services, true);
	}

	/**
	 * 추가된 서비스 목록
	 *
	 * @return array<string, object>
	 */
	public static function getList(): array
	{
		$member_counts = array_column(executeQueryArray('sociallogin.getServiceMemberCounts')->data ?: [], 'member_count', 'service');
		$list = [];
		foreach (array_filter(self::getAvailableServices(), [self::class, 'isRegistered']) as $service)
		{
			$list[$service] = (object)[
				'title' => self::getServiceName($service),
				'is_oidc' => OidcProvider::isValidKey($service),
				'is_enabled' => in_array($service, self::getConfig()->sns_services, true),
				'is_configured' => self::getDriver($service)->isConfigured(),
				'member_count' => intval($member_counts[$service] ?? 0),
			];
		}
		return $list;
	}

	/**
	 * 연결 테스트 화면에 표시할 프로필. 고유 ID와 이메일은 일부만 표시
	 *
	 * @param \Rhymix\Modules\Sociallogin\Drivers\Base $driver
	 */
	public static function getTestProfile($driver): array
	{
		$profile = self::getDriverAuthData($driver->getService())->profile;
		$id = strval($profile['sns_id'] ?? '');
		$email = strval($profile['email_address'] ?? '');
		$image = $profile['profile_image'] ?? '';

		return [
			'id' => mb_substr($id, 0, min(4, intdiv(mb_strlen($id), 2))) . '****',
			'name' => strval($profile['user_name'] ?? ''),
			'email' => $email === '' ? '' : preg_replace('/^(.{1,2}).*(@.*)$/u', '$1***$2', $email),
			'image' => OidcProvider::isValidUrl($image) ? $image : '',
			'extra' => array_keys(array_filter(get_object_vars($driver->getProfileExtend()))),
		];
	}

	/**
	 * 새 OpenID Connect 제공자의 서비스 키 (oidc_ 뒤에 임의의 문자열)
	 *
	 * 화면을 새로고침해도 이미 복사한 Redirect URI가 바뀌지 않도록, 저장하기 전까지는 세션에 보관한 키를 다시 사용
	 */
	public static function getNewOidcKey(): string
	{
		$used = self::getUsedOidcKeys();
		$service = $_SESSION['sociallogin_new_oidc_key'] ?? null;
		while (!OidcProvider::isValidKey($service) || in_array($service, $used, true))
		{
			$service = 'oidc_' . Security::getRandom(12, 'hex');
		}
		return $_SESSION['sociallogin_new_oidc_key'] = $service;
	}

	/**
	 * 새 제공자에 사용할 수 없는 서비스 키 목록
	 *
	 * 삭제한 제공자의 키를 다시 사용하면 기존 회원 연결이 새 제공자의 다른 사람과 일치할 수 있으므로, 연결 기록이 남아 있는 키도 포함
	 */
	public static function getUsedOidcKeys(): array
	{
		$used = array_keys(OidcProvider::getList());
		foreach (['sociallogin.getServiceMemberCounts', 'sociallogin.getSnsUserServices'] as $query_id)
		{
			$output = executeQueryArray($query_id);
			if (!$output->toBool())
			{
				throw new \Rhymix\Framework\Exceptions\QueryError($output->getMessage());
			}
			$used = array_merge($used, array_column($output->data ?: [], 'service'));
		}
		return $used;
	}

	/**
	 * 서비스를 켜거나 끔. 설정 저장은 호출한 쪽에서 처리
	 */
	public static function setEnabled(object $config, string $service, bool $enabled): void
	{
		$services = array_diff($config->sns_services, [$service]);
		if ($enabled)
		{
			$services[] = $service;
		}
		$config->sns_services = array_values(array_intersect(self::getAvailableServices($config), $services));
	}

	/**
	 * 개발자 사이트에 등록해야 하는 주소 (항목 이름 => 주소)
	 */
	public static function getUrlsToRegister(string $service): array
	{
		$site_url = rtrim(getNotEncodedFullUrl(), '/');
		$callback_url = getNotEncodedFullUrl('', 'module', 'sociallogin', 'act', 'procSocialloginCallback', 'service', $service);

		return match ($service)
		{
			'google' => ['승인된 JavaScript 원본 (Authorized JavaScript Origins)' => $site_url, '승인된 리디렉션 URI (Redirect URL)' => $callback_url],
			'naver' => ['서비스 URL' => $site_url . '/', '네이버 로그인 Callback URL' => $callback_url],
			'kakao' => ['앱 대표 도메인' => $site_url, '카카오 로그인 리다이렉트 URI' => $callback_url],
			'twitter' => ['콜백 URI / 리다이렉트 URL' => $callback_url, '웹사이트 URL' => $site_url],
			'apple' => ['Domains and Subdomains' => parse_url($site_url, PHP_URL_HOST), 'Return URLs' => $callback_url,
				'Server-to-Server Notification Endpoint' => getNotEncodedFullUrl('', 'module', 'sociallogin', 'act', 'procSocialloginAppleNotification')],
			default => ['Redirect URI' => $callback_url],
		};
	}
}
