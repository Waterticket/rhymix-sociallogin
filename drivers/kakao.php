<?php

namespace Rhymix\Modules\Sociallogin\Drivers;

class Kakao extends Base
{
	const KAKAO_OAUTH2_URI = 'https://kauth.kakao.com/oauth/';
	const KAKAO_API_URI = 'https://kapi.kakao.com/';
	
	/**
	 * 클라이언트 시크릿은 카카오에서 활성화한 경우에만 필요하므로 REST API 키만 확인
	 */
	public function isConfigured(): bool
	{
		return !empty($this->config->kakao_client_id);
	}

	public function checkCredentials(): string
	{
		$this->requestToken([
			'code'         => 'sociallogin-credential-check',
			'grant_type'   => 'authorization_code',
			'redirect_uri' => getNotEncodedFullUrl('', 'module', 'sociallogin', 'act', 'procSocialloginCallback', 'service', 'kakao'),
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
		// PKCE : 원본 값은 세션에만 보관하고 해시만 전송
		$_SESSION['sociallogin_auth']['code_verifier'] = \Rhymix\Framework\Security::getRandom(64);

		// 요청 파라미터
		$params = [
			'response_type' => 'code',
			'client_id'     => $this->config->kakao_client_id,
			'redirect_uri'  => getNotEncodedFullUrl('', 'module', 'sociallogin', 'act', 'procSocialloginCallback', 'service', 'kakao'),
			'state'         => $_SESSION['sociallogin_auth']['state'],
			'code_challenge'        => rtrim(strtr(base64_encode(hash('sha256', $_SESSION['sociallogin_auth']['code_verifier'], true)), '+/', '-_'), '='),
			'code_challenge_method' => 'S256',
		];

		return self::KAKAO_OAUTH2_URI . 'authorize?' . http_build_query($params, '', '&');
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
			return new \BaseObject(-1, 'msg_invalid_request');
		}

		// 사용자가 동의를 취소했거나 카카오에서 오류를 반환한 경우
		if ($error = \Context::get('error'))
		{
			if ($error === 'access_denied')
			{
				return new \BaseObject(-1, lang('sociallogin.msg_kakao_access_denied'));
			}
			return new \BaseObject(-1, sprintf(lang('sociallogin.msg_kakao_api_error'), preg_replace('/[^a-zA-Z0-9_]/', '', strval($error))));
		}

		if (!\Context::get('code'))
		{
			return new \BaseObject(-1, 'msg_invalid_request');
		}

		// API 요청 : 엑세스 토큰 (PKCE 적용 전에 시작한 로그인에는 code_verifier가 없으므로 생략)
		$token = $this->requestToken(array_filter([
			'code'          => \Context::get('code'),
			'grant_type'    => 'authorization_code',
			'redirect_uri'  => getNotEncodedFullUrl('', 'module', 'sociallogin', 'act', 'procSocialloginCallback', 'service', 'kakao'),
			'code_verifier' => $_SESSION['sociallogin_auth']['code_verifier'] ?? null,
		]));

		// 토큰 발급 실패
		if (empty($token['access_token']))
		{
			return new \BaseObject(-1, sprintf(lang('sociallogin.msg_kakao_api_error'), $token['error_code'] ?? 'token'));
		}

		// 토큰 삽입
		$accessValue['access'] = $token['access_token'];
		$accessValue['refresh'] = $token['refresh_token'] ?? '';

		\Rhymix\Modules\Sociallogin\Base::setDriverAuthData('kakao', 'token', $accessValue);
		
		return new \BaseObject();
	}

	/**
	 * @brief 인증 후 프로필을 가져옴.
	 * @return \BaseObject
	 */
	function getSNSUserInfo()
	{
		// 토큰 체크
		$serviceAccessData = \Rhymix\Modules\Sociallogin\Base::getDriverAuthData('kakao');
		if (!$serviceAccessData->token['access'])
		{
			return new \BaseObject(-1, 'msg_errer_api_connect');
		}

		// API 요청 : 프로필
		if (empty(($profile = $this->requestAPI('v2/user/me', ['secure_resource' => 'true'], $serviceAccessData->token['access']))['id']))
		{
			// API 요청 : 앱 가입 (프로필을 불러올 수 없다면)
			$this->requestAPI('v1/user/signup', [], $serviceAccessData->token['access']);

			// API 요청 : 프로필 (앱 가입 후 재요청)
			if (empty(($profile = $this->requestAPI('v2/user/me', ['secure_resource' => 'true'], $serviceAccessData->token['access']))['id']))
			{
				// 일시적인 오류로 기존 회원의 카카오 연결이 해제되지 않도록 토큰을 비워 롤백(연결 해제)을 막음
				\Rhymix\Modules\Sociallogin\Base::setDriverAuthData('kakao', 'token', ['access' => '', 'refresh' => '']);
				return new \BaseObject(-1, 'msg_errer_api_connect');
			}
		}

		$account = $profile['kakao_account'] ?? [];

		// 이메일 (카카오에서 유효하고 인증된 것으로 확인된 경우에만 사용)
		if (!empty($account['email']) && ($account['is_email_valid'] ?? false) === true && ($account['is_email_verified'] ?? false) === true)
		{
			$profileValue['email_address'] = $account['email'];
		}

		$profileValue['sns_id'] = $profile['id'];
		// properties는 지원이 중단된 위치이지만 기존 회원의 정보가 사라지지 않도록 예비로 사용
		$profileValue['user_name'] = ($account['profile']['nickname'] ?? $profile['properties']['nickname'] ?? '') ?: 'Kakao User';
		$profileValue['profile_image'] = $account['profile']['profile_image_url'] ?? $profile['properties']['profile_image'] ?? '';
		// 카카오는 프로필 주소를 제공하지 않음
		$profileValue['url'] = '';
		// 가입할 때 회원 정보에 입력할 항목만 사용
		$profileValue['etc'] = ['kakao_account' => array_intersect_key($account, array_flip(['birthyear', 'birthday', 'birthday_type', 'phone_number', 'name', 'gender', 'age_range']))];

		\Rhymix\Modules\Sociallogin\Base::setDriverAuthData('kakao', 'profile', $profileValue);
		
		return new \BaseObject();
	}

	/**
	 * @brief 토큰 파기 (SNS 해제 또는 회원 삭제시 실행)
	 */
	function revokeToken(string $access_token = '')
	{
		// 토큰 체크
		if (!$access_token)
		{
			return;
		}

		// API 요청 : 토큰 파기
		$this->requestAPI('v1/user/unlink', [], $access_token);
	}

	/**
	 * @brief 토큰 새로고침 (로그인 지속이 되어 토큰 만료가 될 경우를 대비)
	 */
	public function refreshToken(string $refresh_token = ''): array
	{
		// 토큰 체크
		if (!$refresh_token)
		{
			return [];
		}

		// API 요청 : 토큰 새로고침
		$token = $this->requestToken([
			'refresh_token' => $refresh_token,
			'grant_type'    => 'refresh_token',
		]);

		// 새로고침 된 토큰 삽입 (새로고침 토큰은 만료가 가까울 때만 새로 발급됨)
		$returnTokenData = [];
		$returnTokenData['access'] = $token['access_token'] ?? '';
		$returnTokenData['refresh'] = $token['refresh_token'] ?? '';
		return $returnTokenData;
	}

	/**
	 * @brief 프로필 확장 (가입시 추가 기입)
	 */
	function getProfileExtend()
	{
		// 프로필 체크
		if (!$profile = \Rhymix\Modules\Sociallogin\Base::getDriverAuthData('kakao')->profile['etc'])
		{
			return parent::getProfileExtend();
		}

		$extend = parent::getProfileExtend();

		// 생일 (출생연도가 없거나 음력이면 정확한 양력 날짜를 알 수 없으므로 입력하지 않음)
		$account = $profile['kakao_account'] ?? [];
		if (!empty($account['birthyear']) && !empty($account['birthday']) && ($account['birthday_type'] ?? '') !== 'LUNAR')
		{
			$extend->birthday = $account['birthyear'] . $account['birthday'];
		}

		// 전화번호 (+82 10-1234-5678 형식)
		$extend->phone_number = strval($account['phone_number'] ?? '');

		// 이름 (실명이므로 공개되는 닉네임과 SNS 프로필 이름에는 사용하지 않음)
		$extend->user_name = strval($account['name'] ?? '');

		// 성별
		$extend->gender = match ($account['gender'] ?? '')
		{
			'male' => lang('sociallogin.sns_gender_male'),
			'female' => lang('sociallogin.sns_gender_female'),
			default => '',
		};

		// 연령대 (15~19는 10대로, 10세 미만은 입력하지 않음)
		if (($age = intdiv(intval($account['age_range'] ?? 0), 10) * 10) > 0)
		{
			$extend->age = $age . '대';
		}

		return $extend;
	}

	/**
	 * 인증된 이메일만 프로필에 저장하므로 이메일이 있으면 인증된 것으로 판단
	 */
	public function isEmailVerified(): bool
	{
		return !empty(\Rhymix\Modules\Sociallogin\Base::getDriverAuthData('kakao')->profile['email_address']);
	}

	function getProfileImage()
	{
		// 최대한 큰 사이즈의 프로필 이미지를 반환하기 위하여
		return preg_replace('/\?.*/', '', \Rhymix\Modules\Sociallogin\Base::getDriverAuthData('kakao')->profile['profile_image']);
	}

	/**
	 * @brief 토큰 발급 및 새로고침 요청 (클라이언트 시크릿은 설정된 경우에만 전송)
	 */
	protected function requestToken(array $params): array
	{
		$params['client_id'] = $this->config->kakao_client_id;
		if (!empty($this->config->kakao_client_secret))
		{
			$params['client_secret'] = $this->config->kakao_client_secret;
		}

		return $this->requestAPI('token', $params);
	}

	/**
	 * @brief API 요청 (오류 코드를 확인할 수 있도록 실패한 응답의 본문도 반환)
	 */
	function requestAPI($url, $post = [], $authorization = null): array
	{
		$headers = ['Content-Type' => 'application/x-www-form-urlencoded'];
		if ($authorization)
		{
			$headers['Authorization'] = 'Bearer ' . $authorization;
		}

		$response = \Rhymix\Framework\HTTP::request(($url == 'token') ? self::KAKAO_OAUTH2_URI . 'token' : self::KAKAO_API_URI . $url, 'POST', $post, $headers, [], ['timeout' => 3]);
		$this->_recordError($response);
		$result = json_decode(strval($response->getBody()), true);

		return is_array($result) ? $result : [];
	}
}
