{{-- OpenID Connect 제공자의 추가 및 수정 --}}
@php
	$steps = ['oidc_basic', 'oidc_issuer', 'oidc_client', 'oidc_scope', 'oidc_button'];
	// 수정할 때는 키 입력 단계부터 표시
	$initial_step = $is_new ? 0 : 2;
	$has_secret = $oidc_provider->client_secret !== '';
	// 예전에 업로드와 URL을 모두 저장했다면 실제로 표시되는 업로드 아이콘을 선택
	$use_icon_url = $oidc_provider->icon_file === '' && $oidc_provider->icon_url !== '';
	$endpoint_labels = [
		'authorization_endpoint' => 'Authorization Endpoint',
		'token_endpoint' => 'Token Endpoint',
		'userinfo_endpoint' => 'UserInfo Endpoint',
		'jwks_uri' => 'JWKS URI',
		'revocation_endpoint' => 'Revocation Endpoint',
	];
	$has_manual_endpoints = $oidc_provider->discovery_url . $oidc_provider->authorization_endpoint . $oidc_provider->token_endpoint . $oidc_provider->userinfo_endpoint . $oidc_provider->jwks_uri . $oidc_provider->revocation_endpoint !== '';
@endphp
@include('_header')

<div class="sl-admin">
	<div class="sla-title sla-form-title">
		@include('_icon', ['service' => $is_new ? '' : $service_key])
		<h2>{{ $service_title }} {{ $is_new ? $lang->cmd_add_service : $lang->cmd_edit_service }}</h2>
	</div>

	<form action="./" method="post" enctype="multipart/form-data" class="sla-card sla-wizard" data-wizard="{{ $initial_step }}" data-new="{{ $is_new ? 'Y' : 'N' }}" novalidate>
		<input type="hidden" name="module" value="sociallogin" />
		<input type="hidden" name="act" value="procSocialloginAdminSaveService" />
		<input type="hidden" name="service" value="{{ $service_key }}" />
		<input type="hidden" name="is_new" value="{{ $is_new ? 'Y' : 'N' }}" />
		@include('_wizard_steps')

		<section data-step @if ($initial_step !== 0) hidden @endif>
			<h3 class="sla-step-title" tabindex="-1">{{ $lang->service_step_oidc_basic }}</h3>
			<p class="sla-step-desc">{{ $lang->about_step_oidc_basic }}</p>
			<p class="sla-notice">{{ $lang->about_oidc }}</p>
			<div class="sla-field">
				<label for="name">{{ $lang->oidc_name }} <small>{{ $lang->optional_field }}</small></label>
				<input type="text" name="name" id="name" class="sla-input" value="{{ $oidc_provider->name|escape }}" maxlength="40" placeholder="OpenID Connect" autocomplete="off" aria-describedby="name_help" />
				<p class="sla-help" id="name_help">{{ $lang->about_oidc_name }}</p>
			</div>
			@include('_wizard_register')
		</section>

		<section data-step @if ($initial_step !== 1) hidden @endif>
			<h3 class="sla-step-title" tabindex="-1">{{ $lang->service_step_oidc_issuer }}</h3>
			<p class="sla-step-desc">{{ $lang->about_step_oidc_issuer }}</p>
			<div class="sla-field">
				<label for="oidc_issuer">{{ $lang->oidc_issuer }}</label>
				<div class="sla-input-group">
					<input type="url" name="issuer" id="oidc_issuer" class="sla-input is-code" value="{{ $oidc_provider->issuer|escape }}" placeholder="https://" aria-describedby="oidc_issuer_help" @required($oidc_provider->discovery_url === '') />
					<button type="button" class="sla-btn" id="oidc_discover" data-failed="{{ $lang->msg_oidc_discovery_failed }}">{{ $lang->cmd_oidc_discover }}</button>
				</div>
				<p id="oidc_discover_result" class="sla-alert" role="status" data-success="{{ $lang->msg_oidc_discovered }}" hidden></p>
				<p class="sla-help" id="oidc_issuer_help">{{ $lang->about_oidc_issuer }}</p>
			</div>
			<details id="oidc_manual_endpoints" class="sla-details" @if ($has_manual_endpoints) open @endif>
				<summary>{{ $lang->oidc_manual_endpoints }}</summary>
				<p class="sla-help">{{ $lang->about_oidc_manual_endpoints }}</p>
				<div class="sla-field">
					<label for="oidc_discovery_url">Discovery URL</label>
					<input type="url" name="discovery_url" id="oidc_discovery_url" class="sla-input is-code" value="{{ $oidc_provider->discovery_url|escape }}" />
				</div>
				@foreach ($endpoint_labels as $name => $label)
					<div class="sla-field">
						<label for="{{ $name }}">{{ $label }}</label>
						<input type="url" name="{{ $name }}" id="{{ $name }}" class="sla-input is-code" value="{{ $oidc_provider->{$name} }}" data-endpoint="{{ $name }}" />
					</div>
				@endforeach
			</details>
		</section>

		<section data-step @if ($initial_step !== 2) hidden @endif>
			<h3 class="sla-step-title" tabindex="-1">{{ $lang->service_step_oidc_client }}</h3>
			<p class="sla-step-desc">{{ $lang->about_step_oidc_client }}</p>
			<div class="sla-field">
				<label for="client_id">Client ID</label>
				<input type="text" name="client_id" id="client_id" class="sla-input is-code" value="{{ $oidc_provider->client_id|escape }}" autocomplete="off" spellcheck="false" aria-describedby="client_id_help" required />
				<p class="sla-help" id="client_id_help">{{ $lang->about_oidc_client_id }}</p>
			</div>
			<div class="sla-field">
				<label for="oidc_auth_method">{{ $lang->oidc_auth_method }}</label>
				<select name="token_endpoint_auth_method" id="oidc_auth_method" class="sla-input" aria-describedby="oidc_auth_method_help">
					@foreach (\Rhymix\Modules\Sociallogin\Models\OidcProvider::AUTH_METHODS as $method)
						<option value="{{ $method }}" @selected($oidc_provider->token_endpoint_auth_method === $method)>{{ $method }}</option>
					@endforeach
				</select>
				<p class="sla-help" id="oidc_auth_method_help">{{ $lang->about_oidc_auth_method }}</p>
			</div>
			<div class="sla-field" id="oidc_secret_field" @if ($oidc_provider->token_endpoint_auth_method === 'none') hidden @endif>
				<label for="oidc_client_secret">Client Secret</label>
				<div class="sla-input-group">
					<input type="password" name="client_secret" id="oidc_client_secret" class="sla-input is-code" value="" autocomplete="new-password" data-saved="{{ $has_secret ? 'Y' : 'N' }}" @if ($has_secret) placeholder="••••••••••••" aria-describedby="oidc_client_secret_help" @endif @required(!$has_secret && $oidc_provider->token_endpoint_auth_method !== 'none') />
					<button type="button" class="sla-btn" data-reveal="oidc_client_secret" data-hide="{{ $lang->cmd_hide_secret }}">{{ $lang->cmd_show_secret }}</button>
				</div>
				@if ($has_secret)
					<p class="sla-help" id="oidc_client_secret_help">{{ $lang->about_oidc_client_secret_saved }}</p>
				@endif
			</div>
			@include('_switch_field', ['name' => 'use_pkce', 'title' => 'PKCE (S256)', 'description' => $lang->about_oidc_use_pkce, 'value' => $oidc_provider->use_pkce])
		</section>

		<section data-step @if ($initial_step !== 3) hidden @endif>
			<h3 class="sla-step-title" tabindex="-1">{{ $lang->service_step_oidc_scope }}</h3>
			<p class="sla-step-desc">{{ $lang->about_step_oidc_scope }}</p>
			<div class="sla-field">
				<label for="scopes">Scope</label>
				<input type="text" name="scopes" id="scopes" class="sla-input is-code" value="{{ $oidc_provider->scopes|escape }}" placeholder="openid profile email" autocomplete="off" spellcheck="false" aria-describedby="scopes_help" />
				<p class="sla-help" id="scopes_help">{{ $lang->about_oidc_scopes }}</p>
			</div>
			@include('_switch_field', ['name' => 'require_verified_email', 'title' => $lang->oidc_require_verified_email, 'description' => $lang->about_oidc_require_verified_email, 'value' => $oidc_provider->require_verified_email])
		</section>

		<section data-step @if ($initial_step !== 4) hidden @endif>
			<h3 class="sla-step-title" tabindex="-1">{{ $lang->service_step_oidc_button }}</h3>
			<p class="sla-step-desc">{{ $lang->about_step_oidc_button }}</p>
			<div class="sla-field">
				<span class="sla-field-title" id="oidc_icon_title">{{ $lang->oidc_icon }}</span>
				<div class="sla-segments" role="radiogroup" aria-labelledby="oidc_icon_title">
					<label><input type="radio" name="icon_type" value="upload" @checked(!$use_icon_url) /><span>{{ $lang->oidc_icon_upload }}</span></label>
					<label><input type="radio" name="icon_type" value="url" @checked($use_icon_url) /><span>{{ $lang->oidc_icon_url }}</span></label>
				</div>
				<div data-icon-type="upload" @if ($use_icon_url) hidden @endif>
					<div class="sla-input-group">
						@if ($oidc_display && !$use_icon_url)
							<img src="{{ $oidc_display->icon_url }}" class="sla-icon-preview" alt="{{ $lang->oidc_icon_preview }}" width="38" height="38" referrerpolicy="no-referrer" />
						@endif
						<input type="file" name="icon_upload" id="oidc_icon_upload" class="sla-input" aria-label="{{ $lang->oidc_icon_upload }}" accept="image/png,image/jpeg,image/webp,image/gif" data-max-size="{{ \Rhymix\Modules\Sociallogin\Models\OidcProvider::ICON_MAX_SIZE }}" data-too-large="{{ $lang->msg_oidc_invalid_icon_file }}" aria-describedby="oidc_icon_help" />
					</div>
					@if ($oidc_provider->icon_file !== '')
						<label class="sla-check"><input type="checkbox" name="delete_icon" value="Y" /> {{ $lang->oidc_delete_icon }}</label>
					@endif
					<p class="sla-help" id="oidc_icon_help">{{ $lang->about_oidc_icon }}</p>
				</div>
				<div data-icon-type="url" @if (!$use_icon_url) hidden @endif>
					<div class="sla-input-group">
						@if ($oidc_display && $use_icon_url)
							<img src="{{ $oidc_display->icon_url }}" class="sla-icon-preview" alt="{{ $lang->oidc_icon_preview }}" width="38" height="38" referrerpolicy="no-referrer" />
						@endif
						<input type="text" name="icon_url" id="icon_url" class="sla-input is-code" aria-label="{{ $lang->oidc_icon_url }}" value="{{ $oidc_provider->icon_url|escape }}" placeholder="https://" aria-describedby="icon_url_help" />
					</div>
					<p class="sla-help" id="icon_url_help">{{ $lang->about_oidc_icon_url }}</p>
				</div>
			</div>
			<div class="sla-field-pair">
				@foreach (['bg_color' => $lang->oidc_bg_color, 'text_color' => $lang->oidc_text_color] as $name => $label)
					<div class="sla-field">
						<label for="{{ $name }}">{{ $label }}</label>
						<div class="sla-input-group">
							<input type="color" data-color-for="{{ $name }}" value="{{ $oidc_provider->{$name} ?: ($name === 'bg_color' ? '#ffffff' : '#111827') }}" aria-label="{{ $label }}" />
							<input type="text" name="{{ $name }}" id="{{ $name }}" class="sla-input is-code" value="{{ $oidc_provider->{$name} }}" maxlength="7" pattern="#[0-9a-fA-F]{6}" placeholder="#RRGGBB" autocomplete="off" aria-describedby="color_help" />
						</div>
					</div>
				@endforeach
			</div>
			<p class="sla-help" id="color_help">{{ $lang->about_oidc_colors }}</p>
			@if ($is_new)
				@include('_switch_field', ['name' => 'enabled', 'title' => $lang->enable_after_save, 'description' => $lang->about_enable_after_save, 'value' => 'Y'])
			@endif
		</section>

		@include('_wizard_actions')
	</form>
</div>
