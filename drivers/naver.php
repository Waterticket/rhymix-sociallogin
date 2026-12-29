<?php

namespace Rhymix\Modules\Sociallogin\Drivers;

class Naver extends Base
{
	const NAVER_OAUTH2_URI = 'https://nid.naver.com/oauth2.0/';
	
	/**
	 * 네이버는 인증 코드 방식에서 키보다 코드를 먼저 확인하므로, 가짜 refresh 토큰으로 점검
	 */
	public function checkCredentials(): string
	{
		$this->requestAPI('token', [
			'refresh_token' => 'sociallogin-credential-check',
			'grant_type'    => 'refresh_token',
			'client_id'     => $this->config->naver_client_id,
			'client_secret' => $this->config->naver_client_secret,
		]);

		// 오류 코드는 모두 invalid_request이므로 설명으로 구분 (키가 틀리면 invalid client_info)
		return $this->_judgeCredentials('/refresh.?token/i', '/client/i');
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
			'response_type' => 'code',
			'client_id'     => $this->config->naver_client_id,
			'redirect_uri'  => getNotEncodedFullUrl('', 'module', 'sociallogin', 'act', 'procSocialloginCallback', 'service', 'naver'),
			'state'         => $_SESSION['sociallogin_auth']['state'],
		);

		return self::NAVER_OAUTH2_URI . 'authorize?' . http_build_query($params, '', '&');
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

		// 사용자가 동의를 취소했거나 네이버에서 오류를 반환한 경우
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
			'state'         => \Context::get('state'),
			'grant_type'    => 'authorization_code',
			'client_id'     => $this->config->naver_client_id,
			'client_secret' => $this->config->naver_client_secret,
		));
		
		if (empty($token['access_token']))
		{
			return $this->_createError('msg_errer_api_connect', $this->lastErrorCode, 'token_error');
		}

		// 토큰 삽입
		$accessValue['access'] = $token['access_token'];
		$accessValue['refresh'] = $token['refresh_token'] ?? '';

		\Rhymix\Modules\Sociallogin\Base::setDriverAuthData('naver', 'token', $accessValue);

		return new \BaseObject();
	}

	/**
	 * @brief 인증 후 프로필을 가져옴.
	 * @return \BaseObject
	 */
	function getSNSUserInfo()
	{
		$serviceAccessData = \Rhymix\Modules\Sociallogin\Base::getDriverAuthData('naver');
		
		// 토큰 체크
		if (!$serviceAccessData->token['access'])
		{
			return $this->_createError('msg_errer_api_connect', 'token_error');
		}

		// API 요청 : 프로필
		$profile = $this->requestAPI('https://openapi.naver.com/v1/nid/me', array(), $serviceAccessData->token['access']);

		// 프로필 데이터가 없다면 오류
		if (!($profile = $profile['response'] ?? null))
		{
			return $this->_createError('msg_errer_api_connect', $this->lastErrorCode, 'profile_error');
		}

		// 이메일 주소
		if (!empty($profile['email']))
		{
			$profileValue['email_address'] = $profile['email'];
		}

		// ID
		$profileValue['sns_id'] = $profile['id'];

		// 닉네임 (제공되지 않을 수 있으며, 실명은 공개되지 않도록 대신 사용하지 않음)
		$profileValue['user_name'] = ($profile['nickname'] ?? '') ?: 'Naver User';

		// 프로필 이미지
		$profileValue['profile_image'] = $profile['profile_image'] ?? '';

		// 프로필 URL : 네이버는 프로필 주소를 제공하지 않음
		$profileValue['url'] = '';

		// 가입할 때 회원 정보에 입력할 항목만 사용
		$profileValue['etc'] = array_intersect_key($profile, array_flip(['birthyear', 'birthday', 'gender', 'age', 'mobile', 'name']));

		\Rhymix\Modules\Sociallogin\Base::setDriverAuthData('naver', 'profile', $profileValue);

		return new \BaseObject();
	}

	/**
	 * @brief 토큰 파기 (SNS 해제 또는 회원 삭제시 실행)
	 */
	public function revokeToken(string $access_token = '')
	{
		// 토큰 체크
		if (!$access_token)
		{
			return;
		}

		// API 요청 : 토큰 파기
		$this->requestAPI('revoke', array(
			'token'           => $access_token,
			'token_type_hint' => 'access_token',
			'client_id'       => $this->config->naver_client_id,
			'client_secret'   => $this->config->naver_client_secret,
		));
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
		$token = $this->requestAPI('token', array(
			'refresh_token' => $refresh_token,
			'grant_type'    => 'refresh_token',
			'client_id'     => $this->config->naver_client_id,
			'client_secret' => $this->config->naver_client_secret,
		));

		// 새로고침 된 토큰 삽입
		$returnTokenData = [];
		
		$returnTokenData['access'] = $token['access_token'] ?? '';
		$returnTokenData['refresh'] = $refresh_token;
		return $returnTokenData;
	}

	/**
	 * @brief 프로필 확장 (가입시 추가 기입)
	 */
	function getProfileExtend()
	{
		// 프로필 체크
		if (!$profile = \Rhymix\Modules\Sociallogin\Base::getDriverAuthData('naver')->profile['etc'])
		{
			return parent::getProfileExtend();
		}

		$extend = parent::getProfileExtend();

		// 생일 (출생연도가 제공되지 않으면 정확한 날짜를 알 수 없으므로 입력하지 않음)
		if (!empty($profile['birthyear']) && !empty($profile['birthday']))
		{
			$extend->birthday = $profile['birthyear'] . preg_replace('/[^0-9]*?/', '', $profile['birthday']);
		}

		// 성별
		if (($profile['gender'] ?? '') == 'M')
		{
			$extend->gender = lang('sociallogin.sns_gender_male');
		}
		else if (($profile['gender'] ?? '') == 'F')
		{
			$extend->gender = lang('sociallogin.sns_gender_female');
		}

		// 연령대
		if (!empty($profile['age']) && ($age = explode('-', $profile['age'])) && $age[0])
		{
			$extend->age = $age[0] . '대';
		}

		// 휴대전화번호
		$extend->phone_number = strval($profile['mobile'] ?? '');

		// 이름 (실명이므로 공개되는 닉네임과 SNS 프로필 이름에는 사용하지 않음)
		$extend->user_name = strval($profile['name'] ?? '');

		return $extend;
	}

	/**
	 * 네이버는 이메일 인증 여부를 제공하지 않지만, 네이버 계정의 이메일은 인증된 것으로 신뢰
	 */
	public function isEmailVerified(): bool
	{
		return true;
	}

	function getProfileImage()
	{
		// 최대한 큰 사이즈의 프로필 이미지를 반환하기 위하여
		return preg_replace('/\?.*/', '', \Rhymix\Modules\Sociallogin\Base::getDriverAuthData('naver')->profile['profile_image']);
	}

	function requestAPI($url, $post = array(), $authorization = null, $delete = null)
	{
		$headers = ['Content-Type' => 'application/x-www-form-urlencoded'];
		if ($authorization)
		{
			$headers['Pragma'] = 'no-cache';
			$headers['Accept'] = '*/*';
			$headers['Authorization'] = 'Bearer ' . $authorization;
		}

		$response = \Rhymix\Framework\HTTP::request(in_array($url, ['token', 'revoke'], true) ? self::NAVER_OAUTH2_URI . $url : $url, empty($post) ? 'GET' : 'POST', $post, $headers, [], ['timeout' => 3]);
		$this->_recordError($response);

		return $response->getStatusCode() === 200 ? json_decode(strval($response->getBody()), true) : null;
	}
}
