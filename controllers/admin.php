<?php

namespace Rhymix\Modules\Sociallogin\Controllers;

use Context;
use FileHandler;
use Rhymix\Framework\DB;
use Rhymix\Framework\Exception;
use Rhymix\Modules\Sociallogin\Base;
use Rhymix\Modules\Sociallogin\Models\Config as ConfigModel;
use Rhymix\Modules\Sociallogin\Models\Dashboard;
use Rhymix\Modules\Sociallogin\Models\LogCleaner;
use Rhymix\Modules\Sociallogin\Models\OidcProvider;
use Rhymix\Modules\Sociallogin\Models\Service;

class Admin extends Base
{
	/**
	 * 애플 키 파일을 저장하는 경로. 웹에서 접근할 수 없는 files/env 아래에 저장
	 */
	public const APPLE_FILE_DIR = \RX_BASEDIR . 'files/env/social_login/';

	function init()
	{
		Context::set('config', self::getConfig());
		// 마이그레이션 탭은 가져올 소셜XE 테이블이 있을 때만 표시
		Context::set('exists_socialxe', DB::getInstance()->isTableExists('socialxe'));
		// 더 이상 사용하지 않는 예전 인증 기록 테이블이 있으면 삭제할 수 있도록 안내
		Context::set('exists_legacy_log_table', DB::getInstance()->isTableExists('sociallogin_log'));

		// 라이믹스 큐로 자동삭제할 수 없는 경우에만 관리자 페이지에 접속할 때 삭제
		if (!LogCleaner::isNeeded() || !LogCleaner::isSynced())
		{
			LogCleaner::run();
		}

		// 애플 키 파일에 웹으로 접근할 수 있는지 설정 화면에서 확인
		Context::set('is_apple_file_checkable', self::_getAppleSecurityFileRelativePath() !== '');
		Context::set('is_apple_file_movable', self::_isAppleSecurityFileMovable());

		$this->setTemplatePath($this->module_path . 'views');
		Context::loadFile([$this->module_path . 'views/js/sociallogin_admin.js', 'body']);
		Context::loadFile([$this->module_path . 'views/css/admin.scss']);
	}

	/**
	 * 대시보드. 관리자 메뉴에서 모듈을 열면 처음 표시하는 화면
	 */
	function dispSocialloginAdminDashboard()
	{
		$service_list = Service::getList();
		$summary = Dashboard::getSummary(self::_getDashboardPeriod(), $service_list);
		$status = Dashboard::getChecks($summary->services, self::_countUnneededData());

		Context::set('summary', $summary);
		Context::set('checks', $status->checks);
		Context::set('warnings', $status->warnings);
		Context::set('period_list', array_keys(Dashboard::PERIODS));
		Context::set('setup_guide', Service::getSetupGuide($service_list));

		Context::addBrowserTitle(lang('sociallogin.cmd_dashboard'));
		$this->setTemplateFile('dashboard');
	}

	/**
	 * 대시보드의 통계를 다시 집계
	 */
	function procSocialloginAdminRefreshDashboard()
	{
		Dashboard::clearCache();
		$this->setMessage('sociallogin.msg_dashboard_refreshed');
		$this->setRedirectUrl(getNotEncodedUrl('', 'module', 'admin', 'act', 'dispSocialloginAdminDashboard', 'period', self::_getDashboardPeriod()));
	}

	/**
	 * 요청한 조회 기간. 목록에 없는 값이면 기본 기간을 사용
	 */
	protected static function _getDashboardPeriod(): string
	{
		$period = Context::get('period');
		return is_string($period) && isset(Dashboard::PERIODS[$period]) ? $period : Dashboard::DEFAULT_PERIOD;
	}

	/**
	 * 서비스 설정 (추가된 서비스 목록)
	 */
	function dispSocialloginAdminSettingApi()
	{
		$service_list = Service::getList();
		Context::set('service_list', $service_list);

		$service_choices = [];
		foreach (array_keys(Service::FIELDS) as $service)
		{
			$service_choices[$service] = (object)['title' => self::getServiceName($service), 'is_added' => isset($service_list[$service])];
		}
		Context::set('service_choices', $service_choices);
		Context::set('manual_index_url', Service::MANUAL_INDEX_URL);
		Context::set('setup_guide', Service::getSetupGuide($service_list));

		Context::addBrowserTitle(lang('sociallogin.service_setting'));
		$this->setTemplateFile('service_list');
	}

	/**
	 * 서비스 추가 및 수정
	 */
	function dispSocialloginAdminServiceForm()
	{
		$service = strval(Context::get('service'));
		if ($service === Service::NEW_OIDC)
		{
			$service = Service::getNewOidcKey();
		}
		elseif (!self::isSupportedService($service))
		{
			throw new \Rhymix\Framework\Exceptions\TargetNotFound;
		}

		$is_oidc = OidcProvider::isValidKey($service);
		Context::set('service_key', $service);
		Context::set('is_new', !Service::isRegistered($service));
		Context::set('steps', $is_oidc ? Service::OIDC_STEPS : Service::getSteps($service));
		Context::set('service_title', $is_oidc ? (OidcProvider::getProvider($service)->name ?? '') ?: 'OpenID Connect' : self::getServiceName($service));
		Context::set('manual_url', Service::MANUAL_URLS[$is_oidc ? 'oidc' : $service]);
		Context::set('console_url', Service::CONSOLE_URLS[$service] ?? '');
		Context::set('urls_to_register', Service::getUrlsToRegister($service));

		if ($is_oidc)
		{
			Context::set('oidc_provider', OidcProvider::getProvider($service) ?? (object)OidcProvider::DEFAULTS);
			Context::set('oidc_display', OidcProvider::getDisplay($service));
		}
		else
		{
			Context::set('service_fields', Service::FIELDS[$service]);
			Context::set('has_apple_file', $service === 'apple' && self::_getAppleSecurityFile());
		}

		Context::addBrowserTitle(lang(Context::get('is_new') ? 'sociallogin.cmd_add_service' : 'sociallogin.cmd_edit_service'));
		$this->setTemplateFile($is_oidc ? 'service_form_oidc' : 'service_form');
	}

	/**
	 * 서비스 연결 테스트. 서비스를 저장하면 이어서 표시
	 */
	function dispSocialloginAdminServiceTest()
	{
		$service = strval(Context::get('service'));
		if (!self::isSupportedService($service) || !Service::isRegistered($service))
		{
			throw new \Rhymix\Framework\Exceptions\TargetNotFound;
		}

		$result = $_SESSION['sociallogin_test_result'] ?? null;
		$is_oidc = OidcProvider::isValidKey($service);
		Context::set('service_key', $service);
		Context::set('service_title', self::getServiceName($service));
		Context::set('steps', $is_oidc ? Service::OIDC_STEPS : Service::getSteps($service));
		Context::set('is_enabled', in_array($service, self::getConfig()->sns_services, true));
		Context::set('is_configured', self::getDriver($service)->isConfigured());
		Context::set('test_result', ($result['service'] ?? '') === $service ? $result : null);
		Context::set('is_tested', Context::get('tested') === 'Y');
		Context::set('service_notice', $is_oidc ? '' : lang('sociallogin.notice_' . $service));
		Context::set('manual_url', Service::MANUAL_URLS[$is_oidc ? 'oidc' : $service]);
		Context::set('console_url', Service::CONSOLE_URLS[$service] ?? '');
		Context::set('urls_to_register', Service::getUrlsToRegister($service));

		Context::addBrowserTitle(lang('sociallogin.service_step_test'));
		$this->setTemplateFile('service_test');
	}

	function dispSocialloginAdminSetting()
	{
		Context::set('layout_list', getModel('layout')->getLayoutList());
		Context::set('mlayout_list', getModel('layout')->getLayoutList(0, 'M'));
		Context::set('skin_list', getModel('module')->getSkins($this->module_path));
		Context::set('mskin_list', getModel('module')->getSkins($this->module_path, 'm.skins'));
		Context::set('unneeded_data_count', self::_countUnneededData());
		Context::set('use_email_confirm', \MemberModel::getMemberConfig()->enable_confirm === 'Y');
		Context::set('use_phone_verification', ConfigModel::isPhoneVerificationAvailable());
		Context::set('is_google_enabled', in_array('google', self::getConfig()->sns_services, true));
		Context::set('setup_guide', Service::getSetupGuide());

		Context::addBrowserTitle(lang('sociallogin.cmd_environment_setting'));
		$this->setTemplateFile('setting');
	}

	function dispSocialloginAdminLogRecord()
	{
		$category_list = array(
			'auth_request',
			'register',
			'sns_clear',
			'sns_notification',
			'login',
			'recheck',
			'linkage',
			'delete_member',
			'unknown'
		);
		Context::set('category_list', $category_list);

		$search_option = array(
			'nick_name',
			getModel('module')->getModuleConfig('member')->identifier,
			'content',
			'ipaddress'
		);
		Context::set('search_option', $search_option);

		$args = new \stdClass;

		if (($search_target = trim(strval(Context::get('search_target')))) && in_array($search_target, $search_option))
		{
			$args->$search_target = str_replace(' ', '%', trim(strval(Context::get('search_keyword'))));
		}

		$args->page = Context::get('page');

		// 삭제한 서비스의 기록도 조회할 수 있도록 실제 기록에 있는 서비스를 표시
		$log_service_list = array_values(array_filter(array_column(executeQueryArray('sociallogin.getLogServices')->data ?: [], 'service')));
		$log_result_list = array(self::RESULT_SUCCESS, self::RESULT_CANCEL, self::RESULT_ERROR);
		Context::set('log_service_list', $log_service_list);
		Context::set('log_result_list', $log_result_list);

		// 목록에 없는 값은 검색 조건과 화면에서 모두 제외
		$args->category = in_array(Context::get('search_category'), $category_list, true) ? Context::get('search_category') : '';
		$args->service = in_array(Context::get('search_service'), $log_service_list, true) ? Context::get('search_service') : '';
		$args->result = in_array(Context::get('search_result'), $log_result_list, true) ? Context::get('search_result') : '';
		Context::set('search_category', $args->category);
		Context::set('search_service', $args->service);
		Context::set('search_result', $args->result);

		$output = executeQuery('sociallogin.getLogRecordList', $args);

		// 업데이트하기 전에는 테이블이 없어 결과도 없음
		Context::set('total_count', $output->page_navigation->total_count ?? 0);
		Context::set('total_page', $output->page_navigation->total_page ?? 0);
		Context::set('page', $output->page ?? 1);
		Context::set('log_record_list', $output->data ?? []);
		Context::set('page_navigation', $output->page_navigation ?? null);

		Context::addBrowserTitle(lang('sociallogin.cmd_log_record'));
		$this->setTemplateFile('log_record');
	}

	function dispSocialloginAdminSnsList()
	{
		$search_option = array('nick_name', getModel('module')->getModuleConfig('member')->identifier, 'member_srl');
		Context::set('search_option', $search_option);
		// 삭제한 서비스도 연결이 남아 있으면 조회할 수 있도록 실제 연결된 서비스를 표시
		Context::set('service_list', array_column(executeQueryArray('sociallogin.getServiceMemberCounts')->data ?: [], 'service'));

		$args = new \stdClass;

		if (($search_target = trim(strval(Context::get('search_target')))) && in_array($search_target, $search_option))
		{
			$args->$search_target = str_replace(' ', '%', trim(strval(Context::get('search_keyword'))));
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

		Context::addBrowserTitle(lang('sociallogin.sns_list'));
		$this->setTemplateFile('sns_list');
	}

	function dispSocialloginAdminMigration()
	{
		Context::set('exists_sociallogin', DB::getInstance()->isTableExists('sociallogin'));
		Context::addBrowserTitle(lang('sociallogin.cmd_social_migration'));
		$this->setTemplateFile('migration');
	}

	/**
	 * 서비스 추가 및 수정
	 */
	function procSocialloginAdminSaveService()
	{
		$args = Context::getRequestVars();

		// 저장에 실패했을 때 코어가 입력값을 세션과 화면에 복원하면서 시크릿을 노출하지 않도록 요청에서 제거 ($args에는 남아 있음)
		Context::set('client_secret', '', true);

		$service = strval($args->service ?? '');
		$is_oidc = OidcProvider::isValidKey($service);
		$is_new = ($args->is_new ?? '') === 'Y';
		if (!$is_oidc && !in_array($service, self::$default_services, true))
		{
			throw new \Rhymix\Framework\Exceptions\InvalidRequest;
		}
		if ($is_new && ($is_oidc ? in_array($service, Service::getUsedOidcKeys(), true) : Service::isRegistered($service)))
		{
			throw new Exception('sociallogin.msg_service_already_added');
		}
		if (!$is_new && !Service::isRegistered($service))
		{
			throw new \Rhymix\Framework\Exceptions\TargetNotFound;
		}

		$config = self::getConfig();
		$old_provider = $is_oidc ? OidcProvider::getProvider($service) : null;
		$old_apple_file = $service === 'apple' ? self::_getAppleSecurityFile() : false;

		if ($is_oidc)
		{
			OidcProvider::setProvider($config, $service, $provider = self::_getProviderFromRequest($args, $old_provider));
		}
		else
		{
			$values = [];
			foreach (Service::FIELDS[$service] as $name => $field)
			{
				$values[$service . '_' . $name] = trim(strval($args->{$name} ?? ''));
				if ($values[$service . '_' . $name] === '' && empty($field['optional']))
				{
					throw new Exception(sprintf(lang('sociallogin.msg_service_field_required'), $field['label']));
				}
			}
			if ($service === 'apple')
			{
				$values['apple_file_path'] = self::_storeAppleSecurityFile($args->apple_file ?? null) ?? ($old_apple_file ?: throw new Exception('sociallogin.msg_apple_file_required'));
			}
			foreach ($values as $name => $value)
			{
				$config->{$name} = $value;
			}
		}

		$output = getController('module')->insertModuleConfig('sociallogin', $config);
		$is_saved = $output->toBool();

		// 저장했으면 더 이상 사용하지 않는 이전 파일을, 저장하지 못했으면 새로 업로드한 파일을 삭제
		if ($is_oidc && $provider->icon_file !== ($old_provider->icon_file ?? ''))
		{
			OidcProvider::deleteIcon($is_saved ? $old_provider->icon_file ?? '' : $provider->icon_file);
		}
		if ($service === 'apple' && $old_apple_file !== $config->apple_file_path)
		{
			FileHandler::removeFile($is_saved ? strval($old_apple_file) : $config->apple_file_path);
		}
		if (!$is_saved)
		{
			return $output;
		}

		// 키가 바뀌었을 수 있으므로 이전 테스트 결과는 표시하지 않음
		unset($_SESSION['sociallogin_test_result']);

		// AJAX로 저장해도 이동한 테스트 화면에 결과를 표시. 새로 추가한 서비스는 테스트한 후 켜도록 꺼진 상태로 저장
		Context::setValidatorMessage('', lang($is_new ? 'sociallogin.msg_service_added' : 'success_updated'), 'info');
		$this->setRedirectUrl(getNotEncodedUrl('', 'module', 'admin', 'act', 'dispSocialloginAdminServiceTest', 'service', $service));
	}

	/**
	 * 저장된 API 키 점검 (로그인하지 않고 확인)
	 */
	function procSocialloginAdminCheckService()
	{
		$driver = self::_getDriverToTest();
		$status = $driver->checkCredentials();

		$this->add('status', $status);
		$this->add('status_message', lang('sociallogin.msg_test_key_' . $status));
		$this->add('detail', $status === 'valid' ? '' : $driver->getLastError());
	}

	/**
	 * 로그인 테스트 시작. 결과는 procSocialloginCallback에서 처리
	 */
	function procSocialloginAdminStartTest()
	{
		$driver = self::_getDriverToTest();
		$service = $driver->getService();

		unset($_SESSION['sociallogin_test_result']);
		$_SESSION['sociallogin_auth'] = [
			'service' => $service,
			'type' => 'test',
			'mid' => '',
			'redirect' => '',
			'state' => \Rhymix\Framework\Security::getRandom(32),
		];

		try
		{
			$this->setRedirectUrl($driver->createAuthUrl('login'));
		}
		catch (\Throwable $e)
		{
			// OpenID Connect 제공자 정보를 불러오지 못한 경우 등
			unset($_SESSION['sociallogin_auth']);
			$_SESSION['sociallogin_test_result'] = ['service' => $service, 'failed_step' => 'login', 'error' => lang($e->getMessage()), 'detail' => '', 'profile' => []];
			$this->setRedirectUrl(getNotEncodedUrl('', 'module', 'admin', 'act', 'dispSocialloginAdminServiceTest', 'service', $service, 'tested', 'Y'));
		}
	}

	/**
	 * 테스트할 서비스의 드라이버. 꺼진 서비스도 테스트할 수 있음
	 */
	protected static function _getDriverToTest(): \Rhymix\Modules\Sociallogin\Drivers\Base
	{
		$service = strval(Context::get('service'));
		if (!self::isSupportedService($service) || !Service::isRegistered($service))
		{
			throw new \Rhymix\Framework\Exceptions\TargetNotFound;
		}

		$driver = self::getDriver($service);
		if (!$driver->isConfigured())
		{
			throw new Exception('sociallogin.msg_service_not_configured');
		}
		return $driver;
	}

	/**
	 * 서비스 목록에서 변경한 사용 여부를 한꺼번에 저장
	 */
	function procSocialloginAdminSaveServiceUsage()
	{
		$listed = Context::get('listed_services');
		$enabled = Context::get('services') ?: [];
		if (!is_array($listed) || !is_array($enabled))
		{
			throw new \Rhymix\Framework\Exceptions\InvalidRequest;
		}

		$config = self::getConfig();
		foreach ($listed as $service)
		{
			// 화면을 연 뒤 다른 창에서 삭제한 서비스가 있으면 저장하지 않음
			$service = strval($service);
			if (!self::isSupportedService($service) || !Service::isRegistered($service))
			{
				throw new \Rhymix\Framework\Exceptions\TargetNotFound;
			}

			$is_enabled = ($enabled[$service] ?? '') === 'Y';
			// 예전부터 키 없이 켜져 있던 서비스 때문에 다른 서비스를 저장하지 못하는 일이 없도록, 새로 켤 때만 확인
			if ($is_enabled && !in_array($service, $config->sns_services, true) && !self::getDriver($service)->isConfigured())
			{
				throw new Exception(self::getServiceName($service) . ': ' . lang('sociallogin.msg_service_not_configured'));
			}
			Service::setEnabled($config, $service, $is_enabled);
		}

		$output = getController('module')->insertModuleConfig('sociallogin', $config);
		if (!$output->toBool())
		{
			return $output;
		}

		Dashboard::clearCache();

		// AJAX로 저장해도 새로고침한 목록에 결과를 표시
		Context::setValidatorMessage('', lang('success_updated'), 'info');
		$this->setRedirectUrl(getNotEncodedUrl('', 'module', 'admin', 'act', 'dispSocialloginAdminSettingApi'));
	}

	/**
	 * 서비스 사용 여부 변경 (연결 테스트 화면에서 서비스를 켤 때 사용)
	 */
	function procSocialloginAdminToggleService()
	{
		$service = strval(Context::get('service'));
		$enabled = Context::get('enabled') === 'Y';
		if (!self::isSupportedService($service) || !Service::isRegistered($service))
		{
			throw new \Rhymix\Framework\Exceptions\TargetNotFound;
		}
		if ($enabled && !self::getDriver($service)->isConfigured())
		{
			throw new Exception('sociallogin.msg_service_not_configured');
		}

		$config = self::getConfig();
		Service::setEnabled($config, $service, $enabled);
		Dashboard::clearCache();
		return getController('module')->insertModuleConfig('sociallogin', $config);
	}

	/**
	 * 서비스 삭제. 회원의 SNS 연결 정보는 삭제하지 않음
	 */
	function procSocialloginAdminDeleteService()
	{
		$service = strval(Context::get('service'));
		if (!self::isSupportedService($service) || !Service::isRegistered($service))
		{
			throw new \Rhymix\Framework\Exceptions\TargetNotFound;
		}

		$config = self::getConfig();
		$provider = OidcProvider::getProvider($service);
		$apple_file = $service === 'apple' ? self::_getAppleSecurityFile() : false;

		Service::setEnabled($config, $service, false);
		if ($provider)
		{
			OidcProvider::removeProvider($config, $service);
		}
		else
		{
			foreach (Service::FIELDS[$service] as $name => $field)
			{
				$config->{$service . '_' . $name} = '';
			}
			if ($service === 'apple')
			{
				$config->apple_file_path = null;
			}
		}

		$output = getController('module')->insertModuleConfig('sociallogin', $config);
		if (!$output->toBool())
		{
			return $output;
		}

		Dashboard::clearCache();
		if ($provider)
		{
			OidcProvider::deleteIcon($provider->icon_file);
		}
		if ($apple_file)
		{
			FileHandler::removeFile($apple_file);
		}

		$this->setMessage('success_deleted');
		$this->setRedirectUrl(getNotEncodedUrl('', 'module', 'admin', 'act', 'dispSocialloginAdminSettingApi'));
	}

	/**
	 * 입력한 OpenID Connect 제공자 설정을 검증하고, 업로드한 아이콘이 있으면 저장
	 */
	protected static function _getProviderFromRequest(object $args, ?object $current): object
	{
		$input = get_object_vars($args);
		// 체크하지 않은 값은 전송되지 않으므로 기본값(Y)이 적용되지 않도록 지정하고, 공개 클라이언트는 저장된 시크릿을 제거
		$input['use_pkce'] ??= 'N';
		$input['clear_client_secret'] = ($input['token_endpoint_auth_method'] ?? '') === 'none' ? 'Y' : 'N';
		// 아이콘은 업로드와 URL 중 선택한 방식만 저장하고, 선택하지 않은 방식의 입력값은 검증하지 않음
		$icon_type = $input['icon_type'] ?? '';
		if (!in_array($icon_type, ['upload', 'url'], true))
		{
			throw new \Rhymix\Framework\Exceptions\InvalidRequest;
		}
		$icon_url = trim(strval($input['icon_url'] ?? ''));
		$input['icon_url'] = $icon_type === 'url' ? $icon_url : '';
		$provider = OidcProvider::normalize($input, $current);
		if ($provider->issuer . $provider->discovery_url === '')
		{
			throw new Exception(sprintf(lang('sociallogin.msg_service_field_required'), lang('sociallogin.oidc_issuer')));
		}
		if ($provider->client_id === '')
		{
			throw new Exception(sprintf(lang('sociallogin.msg_service_field_required'), 'Client ID'));
		}
		if ($provider->client_secret === '' && $provider->token_endpoint_auth_method !== 'none')
		{
			throw new Exception(sprintf(lang('sociallogin.msg_service_field_required'), 'Client Secret'));
		}

		// 인증 서버 주소를 새로 입력하거나 바꿨다면 연결할 수 있는지 확인. 제공자에 장애가 있어도 다른 설정은 바꿀 수 있도록 주소가 그대로이면 확인하지 않음
		if (array_diff_assoc(array_intersect_key((array)$provider, array_flip(array_merge(['issuer', 'discovery_url'], OidcProvider::ENDPOINTS))), (array)$current))
		{
			OidcProvider::getMetadata($provider);
		}

		$upload_error = $args->icon_upload['error'] ?? UPLOAD_ERR_NO_FILE;
		if ($icon_type === 'url')
		{
			// 주소를 입력하지 않아 업로드한 아이콘이 사라지는 것을 방지
			if ($icon_url === '' && ($provider->icon_file !== '' || $upload_error !== UPLOAD_ERR_NO_FILE))
			{
				throw new Exception(sprintf(lang('sociallogin.msg_service_field_required'), lang('sociallogin.oidc_icon_url')));
			}
			$provider->icon_file = '';
			return $provider;
		}

		if (!in_array($upload_error, [UPLOAD_ERR_OK, UPLOAD_ERR_NO_FILE], true))
		{
			throw new Exception(in_array($upload_error, [UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE], true) ? 'sociallogin.msg_oidc_invalid_icon_file' : 'file.msg_file_upload_error');
		}

		if (is_uploaded_file($args->icon_upload['tmp_name'] ?? ''))
		{
			$provider->icon_file = OidcProvider::storeIcon($args->icon_upload);
		}
		elseif (($args->delete_icon ?? '') === 'Y')
		{
			$provider->icon_file = '';
		}
		elseif ($provider->icon_file === '' && $icon_url !== '')
		{
			// 파일을 선택하지 않아 입력한 아이콘 URL이 사라지는 것을 방지
			throw new Exception(sprintf(lang('sociallogin.msg_service_field_required'), lang('sociallogin.oidc_icon_upload')));
		}
		return $provider;
	}

	/**
	 * 업로드한 애플 키 파일(.p8)을 검증하고 저장
	 *
	 * @return ?string 저장된 파일의 경로. 업로드하지 않았으면 null
	 */
	protected static function _storeAppleSecurityFile($file): ?string
	{
		$upload_error = $file['error'] ?? UPLOAD_ERR_NO_FILE;
		if ($upload_error === UPLOAD_ERR_NO_FILE)
		{
			return null;
		}
		if ($upload_error !== UPLOAD_ERR_OK || !is_uploaded_file($file['tmp_name']) || !openssl_pkey_get_private(file_get_contents($file['tmp_name'])))
		{
			throw new Exception('sociallogin.msg_apple_invalid_file');
		}

		$file_name = self::_getNewAppleSecurityFileName();
		if (!move_uploaded_file($file['tmp_name'], $file_name))
		{
			throw new Exception('file.msg_file_upload_error');
		}
		chmod($file_name, 0600);
		return $file_name;
	}

	/**
	 * 새 애플 키 파일의 경로를 임의의 이름으로 생성하고, 폴더가 없으면 만듦
	 */
	protected static function _getNewAppleSecurityFileName(): string
	{
		FileHandler::makeDir(self::APPLE_FILE_DIR);
		return self::APPLE_FILE_DIR . \Rhymix\Framework\Security::getRandom() . '.p8';
	}

	/**
	 * 애플 키 파일이 사이트 폴더 안에 있어 웹에서 접근할 수 있는지 확인해야 하는 경우 상대 경로를 반환. 그렇지 않으면 빈 문자열
	 */
	protected static function _getAppleSecurityFileRelativePath(): string
	{
		$path = strval(self::_getAppleSecurityFile());
		return str_starts_with($path, \RX_BASEDIR) ? substr($path, strlen(\RX_BASEDIR)) : '';
	}

	/**
	 * 안전한 경로로 옮길 수 있는지 확인 (사이트 폴더 안이면서 files/env 밖)
	 */
	protected static function _isAppleSecurityFileMovable(): bool
	{
		$path = self::_getAppleSecurityFileRelativePath();
		return $path !== '' && !str_starts_with($path, 'files/env/');
	}

	/**
	 * 애플 키 파일에 웹으로 접근할 수 있는지 브라우저에서 확인하기 위한 임시 파일을 생성하거나, 확인을 마친 후 삭제
	 *
	 * 키가 전송되거나 주소가 노출되지 않도록 같은 폴더, 확장자, 권한의 다른 파일을 사용
	 */
	function procSocialloginAdminCheckAppleFile()
	{
		$path = self::_getAppleSecurityFileRelativePath();
		if ($path === '')
		{
			throw new \Rhymix\Framework\Exceptions\TargetNotFound;
		}

		// 여러 창에서 동시에 확인해도 결과가 섞이지 않도록 매번 다른 이름을 사용
		$prefix = dirname($path) . '/access-check-';
		$token = strval(Context::get('finished_token'));
		if ($token !== '')
		{
			if (!preg_match('/^[a-zA-Z0-9]{32}$/D', $token))
			{
				throw new \Rhymix\Framework\Exceptions\InvalidRequest;
			}
			FileHandler::removeFile(\RX_BASEDIR . $prefix . $token . '.p8');
			return;
		}

		// 확인 도중 창을 닫아 남은 파일 정리
		foreach (glob(\RX_BASEDIR . $prefix . '*.p8') ?: [] as $old_file)
		{
			if (filemtime($old_file) < time() - 60)
			{
				FileHandler::removeFile($old_file);
			}
		}

		$token = \Rhymix\Framework\Security::getRandom(32);
		$check_path = $prefix . $token . '.p8';
		if (!\Rhymix\Framework\Storage::write(\RX_BASEDIR . $check_path, $token) || !chmod(\RX_BASEDIR . $check_path, fileperms(\RX_BASEDIR . $path) & 0777))
		{
			throw new Exception('sociallogin.apple_file_unknown');
		}

		$this->add('url', \RX_BASEURL . $check_path);
		$this->add('token', $token);
	}

	/**
	 * 예전 경로에 저장된 애플 키 파일을 안전한 경로로 이동. 관리자가 버튼을 누른 경우에만 실행
	 */
	function procSocialloginAdminMoveAppleFile()
	{
		if (!self::_isAppleSecurityFileMovable())
		{
			throw new Exception('sociallogin.msg_apple_file_not_exposed');
		}

		// 도중에 실패해도 기존 키를 계속 사용할 수 있도록, 복사하고 설정을 저장한 후 이전 파일을 삭제
		$old_file = self::_getAppleSecurityFile();
		$new_file = self::_getNewAppleSecurityFileName();
		if (!\Rhymix\Framework\Storage::copy($old_file, $new_file) || !chmod($new_file, 0600))
		{
			FileHandler::removeFile($new_file);
			throw new Exception('sociallogin.msg_apple_file_move_failed');
		}

		$config = self::getConfig();
		$config->apple_file_path = $new_file;
		$output = getController('module')->insertModuleConfig('sociallogin', $config);
		if (!$output->toBool())
		{
			FileHandler::removeFile($new_file);
			return $output;
		}

		FileHandler::removeFile($old_file);
		if (FileHandler::exists($old_file))
		{
			throw new Exception('sociallogin.msg_apple_file_delete_failed');
		}

		$this->setMessage('sociallogin.msg_apple_file_moved');
		$this->setRedirectUrl(getNotEncodedUrl('', 'module', 'admin', 'act', 'dispSocialloginAdminSettingApi'));
	}

	/**
	 * 서비스 설정 화면에서 입력한 발급자의 제공자 정보를 조회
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
			'sns_profile',
			'sns_manage',
			'layout_srl',
			'skin',
			'mlayout_srl',
			'mskin',
			'sns_login',
			'default_signup',
			'delete_member_forbid',
			'sns_follower_count',
			'sns_suspended_account',
			'sns_keep_signed',
			'use_for_phone_auth',
			'verify_unverified_email',
			'use_google_one_tap',
			'use_last_login',
			'store_token',
			'privacy_policy_url',
		);

		// 개인정보 처리방침 주소는 외부 주소 또는 사이트 내부의 절대 경로만 허용
		$args->privacy_policy_url = trim(strval($args->privacy_policy_url ?? ''));
		if ($args->privacy_policy_url !== '' && !OidcProvider::isValidUrl($args->privacy_policy_url) && !preg_match('~^/(?!/)[^\s\x00-\x1f\x7f"\'<>\\\\]*$~D', $args->privacy_policy_url))
		{
			throw new \Rhymix\Framework\Exception('msg_invalid_privacy_policy_url');
		}

		// 회원 모듈의 메일 인증이 꺼져 있으면 켤 수 없음
		$args->verify_unverified_email = ($args->verify_unverified_email ?? '') === 'Y' && \MemberModel::getMemberConfig()->enable_confirm === 'Y' ? 'Y' : 'N';

		// 회원 모듈의 전화번호 문자 인증이 꺼져 있으면 켤 수 없음
		$args->use_for_phone_auth = ($args->use_for_phone_auth ?? '') === 'Y' && ConfigModel::isPhoneVerificationAvailable() ? 'Y' : 'N';

		// 기본값이 Y이므로 끈 상태를 N으로 저장
		$args->use_last_login = ($args->use_last_login ?? '') === 'Y' ? 'Y' : 'N';

		$config = self::getConfig();

		// Google 서비스가 꺼져 있으면 새로 켤 수 없음. 이미 켜져 있으면 유지하거나 끌 수만 있음
		$args->use_google_one_tap = ($args->use_google_one_tap ?? '') === 'Y' && ($config->use_google_one_tap === 'Y' || in_array('google', $config->sns_services, true)) ? 'Y' : 'N';

		foreach ($config_names as $val)
		{
			$config->{$val} = $args->{$val} ?? null;
		}

		getController('module')->insertModuleConfig('sociallogin', $config);
		LogCleaner::sync();
		Dashboard::clearCache();

		$this->setMessage('success_updated');

		$this->setRedirectUrl(getNotEncodedUrl('', 'module', 'admin', 'act', 'dispSocialloginAdminSetting'));
	}

	/**
	 * 설치 가이드를 숨기거나 다시 표시
	 */
	function procSocialloginAdminToggleSetupGuide()
	{
		$config = self::getConfig();
		$config->hide_setup_guide = Context::get('hide') === 'Y' ? 'Y' : 'N';
		$output = getController('module')->insertModuleConfig('sociallogin', $config);
		if (!$output->toBool())
		{
			return $output;
		}

		$this->add('hidden', $config->hide_setup_guide === 'Y');
		$this->_setSetupGuideRedirectUrl();
	}

	/**
	 * 설치 가이드의 단계를 완료로 표시하거나 취소. 취소하면 그 뒤의 단계도 함께 취소
	 */
	function procSocialloginAdminCompleteSetupStep()
	{
		$step = Context::get('step');
		if (!in_array($step, Service::SETUP_GUIDE_MANUAL_STEPS, true))
		{
			throw new \Rhymix\Framework\Exceptions\InvalidRequest;
		}

		$done = Context::get('done') !== 'N';
		$config = self::getConfig();
		$config->setup_guide_done_steps = $done
			? array_values(array_unique([...Service::getDoneSetupSteps(), $step]))
			: array_values(array_intersect(array_slice(Service::SETUP_GUIDE_MANUAL_STEPS, 0, array_search($step, Service::SETUP_GUIDE_MANUAL_STEPS, true)), Service::getDoneSetupSteps()));
		$output = getController('module')->insertModuleConfig('sociallogin', $config);
		if (!$output->toBool())
		{
			return $output;
		}

		$this->add('step', $step);
		$this->add('done', $done);
		$this->add('done_steps', $config->setup_guide_done_steps);
		$this->_setSetupGuideRedirectUrl();
	}

	/**
	 * 스크립트를 사용할 수 없어 설치 가이드의 버튼을 폼으로 전송한 경우, 버튼을 누른 화면으로 돌아감
	 */
	protected function _setSetupGuideRedirectUrl(): void
	{
		$return_act = Context::get('return_act');
		$this->setRedirectUrl(getNotEncodedUrl('', 'module', 'admin', 'act', in_array($return_act, ['dispSocialloginAdminDashboard', 'dispSocialloginAdminSettingApi', 'dispSocialloginAdminSetting'], true) ? $return_act : 'dispSocialloginAdminSettingApi'));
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
		Dashboard::clearCache();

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
		// 조건이 없으면 모든 기록이 삭제되므로, all이나 올바른 번호가 아니면 거부
		$log_srl = Context::get('log_srl');
		if (!is_scalar($log_srl) || !preg_match('/^(?:all|[1-9][0-9]{0,17})$/D', strval($log_srl)))
		{
			throw new \Rhymix\Framework\Exceptions\InvalidRequest;
		}

		$args = new \stdClass;
		if ($log_srl !== 'all')
		{
			$args->log_srl = $log_srl;
		}

		$output = executeQuery('sociallogin.deleteLogRecord', $args);
		if (!$output->toBool())
		{
			return $output;
		}

		Dashboard::clearCache();
		$this->setMessage('success_deleted');

		$this->setRedirectUrl(getNotEncodedUrl('', 'module', 'admin', 'act', 'dispSocialloginAdminLogRecord'));
	}

	/**
	 * 더 이상 사용하지 않는 예전 인증 기록 테이블을 삭제. 관리자가 안내에서 확인한 경우에만 실행
	 */
	function procSocialloginAdminDropLegacyLogTable()
	{
		// 버튼을 두 번 누른 경우에도 오류 없이 이미 삭제되었다고 안내
		$this->setMessage('sociallogin.msg_legacy_log_table_not_exists');
		if (DB::getInstance()->isTableExists('sociallogin_log'))
		{
			$output = DB::getInstance()->dropTable('sociallogin_log');
			if (!$output->toBool())
			{
				return $output;
			}
			Dashboard::clearCache();
			$this->setMessage('sociallogin.msg_legacy_log_table_dropped');
		}

		// 서비스 화면은 서비스를 지정해야 열 수 있으므로 상단 탭의 화면으로만 이동
		$return_act = Context::get('return_act');
		$this->setRedirectUrl(getNotEncodedUrl('', 'module', 'admin', 'act', in_array($return_act, ['dispSocialloginAdminDashboard', 'dispSocialloginAdminSettingApi', 'dispSocialloginAdminSetting', 'dispSocialloginAdminLogRecord', 'dispSocialloginAdminSnsList', 'dispSocialloginAdminMigration'], true) ? $return_act : 'dispSocialloginAdminSetting'));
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
		Dashboard::clearCache();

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

		if(!empty($config->apple_file_path) && FileHandler::exists($config->apple_file_path))
		{
			return $config->apple_file_path;
		}

		return false;
	}
}
