<?php

namespace Rhymix\Modules\Sociallogin\Controllers;

use Context;
use FileHandler;
use Rhymix\Framework\DB;
use Rhymix\Framework\Exception;
use Rhymix\Modules\Sociallogin\Base;
use Rhymix\Modules\Sociallogin\Models\OidcProvider;

class Admin extends Base
{
	function init()
	{
		Context::set('config', self::getConfig());

		if ($this->module_config->delete_auto_log_record)
		{
			$args = new \stdClass;
			$args->regdate_less = date('YmdHis', strtotime(sprintf('-%d day', $this->module_config->delete_auto_log_record)));
			executeQuery('sociallogin.deleteLogRecordLess', $args);
		}

		$this->setTemplatePath($this->module_path . 'views');
		Context::loadFile([$this->module_path . 'views/js/sociallogin_admin.js', 'body']);
	}

	function dispSocialloginAdminSettingApi()
	{
		// 여러 제공자를 저장할 수 있지만 현재 화면에서는 기본 제공자(oidc)만 편집
		Context::set('oidc_provider', OidcProvider::getProvider('oidc') ?? (object)OidcProvider::DEFAULTS);
		Context::set('oidc_display', OidcProvider::getDisplay('oidc'));

		$this->setTemplateFile('api_setting');
	}

	function dispSocialloginAdminSetting()
	{
		Context::set('layout_list', getModel('layout')->getLayoutList());
		Context::set('mlayout_list', getModel('layout')->getLayoutList(0, 'M'));
		Context::set('skin_list', getModel('module')->getSkins($this->module_path));
		Context::set('mskin_list', getModel('module')->getSkins($this->module_path, 'm.skins'));
		Context::set('available_services', self::getAvailableServices());
		Context::set('unneeded_data_count', self::_countUnneededData());

		$this->setTemplateFile('setting');
	}

	function dispSocialloginAdminLogRecord()
	{
		Context::set('category_list', array(
			'auth_request',
			'register',
			'sns_clear',
			'login',
			'recheck',
			'linkage',
			'delete_member',
			'unknown'
		));

		$search_option = array(
			'nick_name',
			getModel('module')->getModuleConfig('member')->identifier,
			'content',
			'ipaddress'
		);
		Context::set('search_option', $search_option);

		$args = new \stdClass;

		if (($search_target = trim(Context::get('search_target'))) && in_array($search_target, $search_option))
		{
			$args->$search_target = str_replace(' ', '%', trim(Context::get('search_keyword')));
		}

		$args->page = Context::get('page');
		$args->category = Context::get('search_category');

		$output = executeQuery('sociallogin.getLogRecordList', $args);

		Context::set('total_count', $output->page_navigation->total_count);
		Context::set('total_page', $output->page_navigation->total_page);
		Context::set('page', $output->page);
		Context::set('log_record_list', $output->data);
		Context::set('page_navigation', $output->page_navigation);

		$this->setTemplateFile('log_record');
	}

	function dispSocialloginAdminSnsList()
	{
		$search_option = array('nick_name', getModel('module')->getModuleConfig('member')->identifier);
		Context::set('search_option', $search_option);

		$args = new \stdClass;

		if (($search_target = trim(Context::get('search_target'))) && in_array($search_target, $search_option))
		{
			$args->$search_target = str_replace(' ', '%', trim(Context::get('search_keyword')));
		}

		if(Context::get('member_srl'))
		{
			$args->member_srl = Context::get('member_srl');
		}

		if(Context::get('service'))
		{
			$args->service = Context::get('service');
		}

		$args->page = Context::get('page');

		$output = executeQuery('sociallogin.getMemberSnsList', $args);

		Context::set('total_count', $output->page_navigation->total_count);
		Context::set('total_page', $output->page_navigation->total_page);
		Context::set('page', $output->page);
		Context::set('sns_list', $output->data);
		Context::set('page_navigation', $output->page_navigation);

		$this->setTemplateFile('sns_list');
	}

	function dispSocialloginAdminMigration()
	{
		$oDB = DB::getInstance();

		Context::set('exists_sociallogin', $oDB->isTableExists('sociallogin'));
		Context::set('exists_socialxe', $oDB->isTableExists('socialxe'));
		$this->setTemplateFile('migration');
	}

	function procSocialloginAdminSettingApi()
	{
		$args = Context::getRequestVars();

		// 저장에 실패했을 때 코어가 입력값을 세션과 화면에 복원하면서 시크릿을 노출하지 않도록 요청에서 제거 ($args에는 남아 있음)
		Context::set('oidc_client_secret', '', true);

		$config_names = array(
			'twitter_client_id',
			'twitter_client_secret',
			'google_client_id',
			'google_client_secret',
			'naver_client_id',
			'naver_client_secret',
			'kakao_client_id',
			'kakao_client_secret',
			'apple_client_id',
			'apple_team_id',
			'apple_file_key',
		);

		$config = self::getConfig();

		// 잘못된 값이 있으면 다른 설정이나 파일을 변경하기 전에 중단
		$current_provider = OidcProvider::getProvider('oidc');
		$provider = null;
		if (isset($args->oidc_token_endpoint_auth_method))
		{
			$input = [];
			foreach (get_object_vars($args) as $key => $val)
			{
				if (str_starts_with($key, 'oidc_'))
				{
					$input[substr($key, 5)] = $val;
				}
			}
			$provider = OidcProvider::normalize($input, $current_provider);

			$upload_error = $args->oidc_icon_upload['error'] ?? UPLOAD_ERR_NO_FILE;
			if (!in_array($upload_error, [UPLOAD_ERR_OK, UPLOAD_ERR_NO_FILE], true))
			{
				throw new Exception(in_array($upload_error, [UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE], true) ? 'sociallogin.msg_oidc_invalid_icon_file' : 'file.msg_file_upload_error');
			}

			if (is_uploaded_file($args->oidc_icon_upload['tmp_name'] ?? ''))
			{
				$provider->icon_file = OidcProvider::storeIcon($args->oidc_icon_upload);
			}
			elseif (($args->oidc_delete_icon ?? '') === 'Y')
			{
				$provider->icon_file = '';
			}

			// 모든 항목을 비우면 제공자를 제거. 처음부터 사용하지 않는 사이트에 빈 제공자가 등록되는 것도 방지
			if ($provider->name . $provider->issuer . $provider->discovery_url . $provider->client_id . $provider->icon_file . $provider->icon_url === '')
			{
				OidcProvider::removeProvider($config, 'oidc');
			}
			else
			{
				OidcProvider::setProvider($config, 'oidc', $provider);
			}
		}

		foreach ($config_names as $val)
		{
			$config->{$val} = $args->{$val};
		}

		$securityFile = self::_getAppleSecurityFile();

		if(is_uploaded_file($args->apple_file['tmp_name']))
		{
			$random = \Rhymix\Framework\Security::getRandom();

			$file_dir = RX_BASEDIR . 'files/social/apple/';
			if(!FileHandler::isDir($file_dir))
			{
				FileHandler::makeDir($file_dir);
			}
			$fileName = $file_dir . $random . '.p8';

			$uploadBool = move_uploaded_file($args->apple_file['tmp_name'], $fileName);
			if($uploadBool)
			{
				// 이미 잇던 파일을 변경하는 경우 기존 파일을 삭제하고 새롭게 저장.
				if($securityFile)
				{
					FileHandler::removeFile($config->apple_file_path);
				}

				$config->apple_file_path = $fileName;
			}
		}

		if($args->delete_apple_file == 'Y')
		{
			if($securityFile)
			{
				$deleteBool = FileHandler::removeFile($config->apple_file_path);
				if($deleteBool)
				{
					$config->apple_file_path = null;
				}
			}
		}

		$output = getController('module')->insertModuleConfig('sociallogin', $config);
		if (!$output->toBool())
		{
			// 새로 업로드한 아이콘이 남지 않도록 삭제
			if ($provider && $provider->icon_file !== ($current_provider->icon_file ?? ''))
			{
				OidcProvider::deleteIcon($provider->icon_file);
			}
			return $output;
		}

		// 새 설정을 저장한 후에 더 이상 사용하지 않는 아이콘을 삭제
		if ($provider && $current_provider && $provider->icon_file !== $current_provider->icon_file)
		{
			OidcProvider::deleteIcon($current_provider->icon_file);
		}

		$this->setMessage('success_updated');

		$this->setRedirectUrl(getNotEncodedUrl('', 'module', 'admin', 'act', 'dispSocialloginAdminSettingApi'));
	}

	/**
	 * API 설정 화면에서 입력한 발급자의 제공자 정보를 조회
	 */
	function procSocialloginAdminOidcDiscover()
	{
		$url = OidcProvider::getDiscoveryUrl(strval(Context::get('issuer')), strval(Context::get('discovery_url')));

		$this->add('discovery_url', $url);
		$this->add('metadata', OidcProvider::discover($url, true));
	}

	function procSocialloginAdminSetting()
	{
		$args = Context::getRequestVars();

		$config_names = array(
			'delete_auto_log_record',
			'sns_services',
			'sns_profile',
			'sns_manage',
			'layout_srl',
			'skin',
			'mlayout_srl',
			'mskin',
			'sns_login',
			'default_login',
			'default_signup',
			'delete_member_forbid',
			'sns_follower_count',
			'mail_auth_valid_hour',
			'sns_suspended_account',
			'sns_keep_signed',
			'use_for_phone_auth',
			'store_token',
			'privacy_policy_url',
		);

		// 개인정보 처리방침 주소는 외부 주소 또는 사이트 내부의 절대 경로만 허용
		$args->privacy_policy_url = trim(strval($args->privacy_policy_url));
		if ($args->privacy_policy_url !== '' && !OidcProvider::isValidUrl($args->privacy_policy_url) && !preg_match('~^/(?!/)[^\s\x00-\x1f\x7f"\'<>\\\\]*$~D', $args->privacy_policy_url))
		{
			throw new \Rhymix\Framework\Exception('msg_invalid_privacy_policy_url');
		}

		$config = self::getConfig();

		foreach ($config_names as $val)
		{
			$config->{$val} = $args->{$val};
		}

		if(!$args->sns_services)
		{
			$config->sns_services = array();
		}

		getController('module')->insertModuleConfig('sociallogin', $config);

		$this->setMessage('success_updated');

		$this->setRedirectUrl(getNotEncodedUrl('', 'module', 'admin', 'act', 'dispSocialloginAdminSetting'));
	}

	/**
	 * 예전에 저장했지만 더 이상 사용하지 않는 SNS 정보를 삭제. 관리자가 설정 화면에서 확인한 경우에만 실행
	 */
	function procSocialloginAdminDeleteUnneededData()
	{
		if (Context::get('confirm_delete') !== 'Y')
		{
			throw new \Rhymix\Framework\Exception('msg_confirm_delete_unneeded_data');
		}

		$oDB = DB::getInstance();
		$oDB->begin();
		foreach (self::_getUnneededData() as $set => $where)
		{
			if (!$oDB->query('UPDATE sociallogin SET ' . $set . ' WHERE ' . $where))
			{
				$output = $oDB->getError();
				$oDB->rollback();
				return $output;
			}
		}
		$oDB->commit();

		$this->setMessage('success_deleted');

		$this->setRedirectUrl(getNotEncodedUrl('', 'module', 'admin', 'act', 'dispSocialloginAdminSetting'));
	}

	/**
	 * 더 이상 사용하지 않는 정보 (비울 컬럼 => 대상 조건). 토큰은 보관하지 않도록 설정한 경우에만 포함
	 */
	protected static function _getUnneededData(): array
	{
		$list = [
			"email = '', profile_image = '', profile_info = ''" => "email <> '' OR profile_image <> '' OR profile_info <> ''",
			// 네이버와 카카오가 제공하지 않아 임의로 만들었던 프로필 주소
			"profile_url = ''" => "(service = 'naver' AND profile_url <> '') OR (service = 'kakao' AND profile_url = 'https://www.kakao.com/talk')",
		];
		if (self::getConfig()->store_token !== 'Y')
		{
			$list["access_token = '', refresh_token = ''"] = "access_token <> '' OR refresh_token <> ''";
		}
		return $list;
	}

	protected static function _countUnneededData(): int
	{
		$stmt = DB::getInstance()->query('SELECT COUNT(*) AS cnt FROM sociallogin WHERE (' . implode(') OR (', self::_getUnneededData()) . ')');
		return $stmt ? intval($stmt->fetchAll()[0]->cnt) : 0;
	}

	function procSocialloginAdminDeleteLogRecord()
	{
		$args = new \stdClass;

		if (Context::get('date_srl'))
		{
			$args->regdate = Context::get('date_srl');
		}

		$output = executeQuery('sociallogin.deleteLogRecord', $args);
		if (!$output->toBool())
		{
			return $output;
		}

		$this->setMessage('success_deleted');

		$this->setRedirectUrl(getNotEncodedUrl('', 'module', 'admin', 'act', 'dispSocialloginAdminLogRecord'));
	}

	function procSocialloginAdminMigration()
	{
		$oDB = DB::getInstance();

		if(!$oDB->isTableExists('sociallogin'))
		{
			throw new \Rhymix\Framework\Exception('msg_not_exists_table_sociallogin');
		}

		if(!$oDB->isTableExists('socialxe'))
		{
			throw new \Rhymix\Framework\Exception('msg_not_exists_table_socialxe');
		}

		$source = 'INSERT INTO sociallogin (`member_srl`, `service`, `id`, `name`, `email`,`profile_image`, `profile_url`, `profile_info`, `access_token`, `refresh_token`, `linkage`, `regdate`)
			SELECT `member_srl`, `service`, `id`, `name`, `email`,`profile_image`, `profile_url`, `profile_info`, `access_token`, `refresh_token`, `linkage`, `regdate`
			FROM socialxe';
		$oDB->query($source);

		$this->setMessage('success_updated');
		$this->setRedirectUrl(getNotEncodedUrl('', 'module', 'admin', 'act', 'dispSocialloginAdminMigration'));
	}

	/**
	 * 애플 보안 설정 파일의 위치를 가져옵니다.
	 * @return false|string
	 */
	protected static function _getAppleSecurityFile()
	{
		$config = self::getConfig();

		if(!\Rhymix\Framework\Session::isAdmin())
		{
			return false;
		}

		if($config->apple_file_path && FileHandler::exists($config->apple_file_path))
		{
			return $config->apple_file_path;
		}

		return false;
	}
}
