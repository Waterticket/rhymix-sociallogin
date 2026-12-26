<?php

namespace Rhymix\Modules\Sociallogin\Drivers;

class Twitter extends Base
{
	const TWITTER_AUTHORIZE_URI = 'https://x.com/i/oauth2/authorize';
	const TWITTER_API_URI = 'https://api.x.com/2/';

	public function checkCredentials(): string
	{
		$this->requestAPI('oauth2/token', [
			'code'          => 'sociallogin-credential-check',
			'grant_type'    => 'authorization_code',
			'redirect_uri'  => getNotEncodedFullUrl('', 'module', 'sociallogin', 'act', 'procSocialloginCallback', 'service', 'twitter'),
			'code_verifier' => 'sociallogin-credential-check',
		]);

		// X는 인증 코드가 틀리면 invalid_request로 응답하기도 하므로 설명까지 확인
		return $this->_judgeCredentials('/\binvalid_grant\b|authorization code/i', '/\b(?:invalid|unauthorized)_client\b|authorization header/i');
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

		// 요청 파라미터 (로그인에만 사용하므로 새로고침 토큰을 발급하는 offline.access 권한은 요청하지 않음)
		$params = [
			'response_type' => 'code',
			'client_id'     => $this->config->twitter_client_id ?? '',
			'redirect_uri'  => getNotEncodedFullUrl('', 'module', 'sociallogin', 'act', 'procSocialloginCallback', 'service', 'twitter'),
			'scope'         => 'tweet.read users.read users.email',
			'state'         => $_SESSION['sociallogin_auth']['state'],
			'code_challenge'        => rtrim(strtr(base64_encode(hash('sha256', $_SESSION['sociallogin_auth']['code_verifier'], true)), '+/', '-_'), '='),
			'code_challenge_method' => 'S256',
		];

		return self::TWITTER_AUTHORIZE_URI . '?' . http_build_query($params, '', '&', PHP_QUERY_RFC3986);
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

		// 사용자가 동의를 취소했거나 X에서 오류를 반환한 경우
		if ($error = \Context::get('error'))
		{
			if ($error === 'access_denied')
			{
				return new \BaseObject(-1, lang('sociallogin.msg_twitter_access_denied'));
			}
			return new \BaseObject(-1, sprintf(lang('sociallogin.msg_twitter_api_error'), preg_replace('/[^a-zA-Z0-9_]/', '', strval($error))));
		}

		if (!\Context::get('code') || empty($_SESSION['sociallogin_auth']['code_verifier']))
		{
			return new \BaseObject(-1, 'msg_invalid_request');
		}

		// API 요청 : 엑세스 토큰
		$token = $this->requestAPI('oauth2/token', [
			'code'          => \Context::get('code'),
			'grant_type'    => 'authorization_code',
			'redirect_uri'  => getNotEncodedFullUrl('', 'module', 'sociallogin', 'act', 'procSocialloginCallback', 'service', 'twitter'),
			'code_verifier' => $_SESSION['sociallogin_auth']['code_verifier'],
		]);

		// 토큰 발급 실패
		if (empty($token->access_token))
		{
			return new \BaseObject(-1, sprintf(lang('sociallogin.msg_twitter_api_error'), preg_replace('/[^a-zA-Z0-9_]/', '', strval($token->error ?? 'token'))));
		}

		// 토큰 삽입
		\Rhymix\Modules\Sociallogin\Base::setDriverAuthData('twitter', 'token', ['access' => $token->access_token, 'refresh' => '']);

		return new \BaseObject();
	}

	/**
	 * @brief 인증 후 프로필을 가져옴.
	 * @return \BaseObject
	 */
	function getSNSUserInfo()
	{
		// 토큰 체크
		if (!$token = \Rhymix\Modules\Sociallogin\Base::getDriverAuthData('twitter')->token['access'])
		{
			return new \BaseObject(-1, 'msg_errer_api_connect');
		}

		// API 요청 : 프로필 (API v2)
		$profile = $this->requestAPI('users/me?user.fields=confirmed_email,description,entities,profile_image_url,public_metrics', [], $token);
		if (empty($profile->data->id))
		{
			return $this->getErrorOutput($profile);
		}
		$profile = $profile->data;

		// 계정 차단 확인
		if ($this->config->sns_suspended_account == 'Y')
		{
			// API 요청 : 사용자 정보
			$user = $this->requestAPI('users/' . $profile->id, [], $token);
			if (empty($user->data->id))
			{
				return $this->getErrorOutput($user);
			}
		}

		// 팔로워 수 제한
		if ($this->config->sns_follower_count)
		{
			if ($this->config->sns_follower_count > ($profile->public_metrics->followers_count ?? 0))
			{
				$this->revokeToken($token);

				return new \BaseObject(-1, sprintf(\Context::getLang('msg_not_sns_follower_count'), $this->config->sns_follower_count));
			}
		}

		// 이메일 주소
		if (!empty($profile->confirmed_email))
		{
			$profileValue['email_address'] = $profile->confirmed_email;
		}

		// ID, 이름, 프로필 이미지, 프로필 URL
		$profileValue['sns_id'] = $profile->id;
		$profileValue['user_name'] = $profile->name;
		$profileValue['profile_image'] = $profile->profile_image_url ?? '';
		$profileValue['url'] = 'https://x.com/' . $profile->username;
		// 가입할 때 회원 정보에 입력할 항목만 사용
		$profileValue['etc'] = (object)['description' => $profile->description ?? '', 'entities' => $profile->entities ?? null];
		
		\Rhymix\Modules\Sociallogin\Base::setDriverAuthData('twitter', 'profile', $profileValue);

		return new \BaseObject();
	}

	/**
	 * @brief 프로필 확장 (가입시 추가 기입)
	 */
	function getProfileExtend()
	{
		// 프로필 체크
		if (!$profile = \Rhymix\Modules\Sociallogin\Base::getDriverAuthData('twitter')->profile['etc'])
		{
			return parent::getProfileExtend();
		}

		$extend = parent::getProfileExtend();

		// 서명 (자기 소개)
		if (!empty($profile->description))
		{
			$extend->signature = $profile->description;
		}

		// 홈페이지
		if (!empty($profile->entities->url->urls[0]->expanded_url))
		{
			$extend->homepage = $profile->entities->url->urls[0]->expanded_url;
		}

		return $extend;
	}

	/**
	 * @brief 토큰 파기 (SNS 해제 또는 회원 삭제시 실행)
	 */
	function revokeToken(string $access_token = '')
	{
		// 토큰 체크 (OAuth 1.0a 시절에 JSON으로 저장된 토큰은 파기할 수 없으므로 제외)
		if (!$access_token || $access_token[0] === '{')
		{
			return;
		}

		// API 요청 : 토큰 파기
		$this->requestAPI('oauth2/revoke', ['token' => $access_token, 'token_type_hint' => 'access_token']);
	}

	/**
	 * X는 인증된 이메일(confirmed_email)만 제공하므로 이메일이 있으면 인증된 것으로 판단
	 */
	public function isEmailVerified(): bool
	{
		return !empty(\Rhymix\Modules\Sociallogin\Base::getDriverAuthData('twitter')->profile['email_address']);
	}

	function getProfileImage()
	{
		// 최대한 큰 사이즈의 프로필 이미지를 반환하기 위하여
		return str_replace('_normal', '', \Rhymix\Modules\Sociallogin\Base::getDriverAuthData('twitter')->profile['profile_image']);
	}

	/**
	 * @brief 사용자 조회 실패 응답을 오류로 변환 (X가 정지되었다고 응답한 경우에만 정지된 계정으로 안내)
	 */
	private function getErrorOutput(object $result): \BaseObject
	{
		// 오류는 최상위 또는 errors 배열로 반환됨
		$error = $result->errors[0] ?? $result;
		$type = basename(strval($error->type ?? ''));
		if ($type === 'user-suspended' || stripos(strval($error->detail ?? ''), 'has been suspended') !== false)
		{
			return new \BaseObject(-1, 'msg_sns_suspended_account');
		}

		// 오류 종류가 없으면 상태 코드로, 응답 자체가 없으면 연결 오류로 표시
		$code = ($type && $type !== 'about:blank') ? $type : ($error->status ?? $result->status ?? 'connection');
		return new \BaseObject(-1, sprintf(lang('sociallogin.msg_twitter_api_error'), preg_replace('/[^a-zA-Z0-9_-]/', '', strval($code))));
	}

	/**
	 * @brief API 요청 (사용자 토큰이 없으면 클라이언트 인증 정보로 요청하며, 실패한 응답의 본문도 반환)
	 */
	function requestAPI($url, $post = [], $authorization = null): object
	{
		$headers = ['Authorization' => $authorization ? ('Bearer ' . $authorization) : ('Basic ' . base64_encode(($this->config->twitter_client_id ?? '') . ':' . ($this->config->twitter_client_secret ?? '')))];
		if ($post)
		{
			$headers['Content-Type'] = 'application/x-www-form-urlencoded';
		}

		$response = \Rhymix\Framework\HTTP::request(self::TWITTER_API_URI . $url, $post ? 'POST' : 'GET', $post, $headers, [], ['timeout' => 5]);
		$this->_recordError($response);
		$result = json_decode(strval($response->getBody()));

		return is_object($result) ? $result : new \stdClass;
	}
}
