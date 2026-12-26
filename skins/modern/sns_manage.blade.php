@use('Rhymix\Modules\Sociallogin\Models\User', 'SocialloginUserModel')
@include('_header')

<header class="sl-header">
	<h1>{{ $lang->sns_manage }}</h1>
</header>
@include('_message')

<ul class="sl-list">
	@foreach ($sns_services ?: [] as $sns)
		@php
			$sns_info = $sns->register ? SocialloginUserModel::getMemberSnsByService($sns->service) : null;
			$sns_name = $sociallogin_names[$sns->service] ?? ucfirst($sns->service);
		@endphp
		<li class="sl-item">
			@include('_icon', ['service' => $sns->service])
			<div class="sl-item-body">
				<strong>{{ $sns_name }}</strong>
				@if (!$sns_info)
					<span class="sl-muted">{{ $lang->status_sns_no_register }}</span>
				@elseif (preg_match('!^https?://!i', $sns_info->profile_url ?? ''))
					<a href="{{ $sns_info->profile_url }}" target="_blank" rel="noopener noreferrer">{{ $sns_info->name }}</a>
				@else
					<span class="sl-muted">{{ $sns_info->name }}</span>
				@endif
			</div>
			<div class="sl-item-actions">
				@if ($sns_info)
					<form action="./" method="post">
						@csrf
						<input type="hidden" name="module" value="sociallogin" />
						<input type="hidden" name="act" value="procSocialloginSnsLinkage" />
						<input type="hidden" name="mid" value="{{ $mid }}" />
						<input type="hidden" name="error_return_url" value="{{ getRequestUriByServerEnviroment() }}" />
						<input type="hidden" name="service" value="{{ $sns->service }}" />
						<button type="submit" class="sl-switch" role="switch" aria-checked="{{ $sns->linkage === 'Y' ? 'true' : 'false' }}" aria-label="{{ $sns_name }} {{ $lang->linkage }}" title="{{ $lang->about_linkage_sns }}">
							<span>{{ $lang->linkage }}</span>
							<i aria-hidden="true"></i>
						</button>
					</form>
					<form action="./" method="post" data-sl-confirm="{{ $lang->confirm_clear_sns_service }}">
						@csrf
						<input type="hidden" name="module" value="sociallogin" />
						<input type="hidden" name="act" value="procSocialloginSnsClear" />
						<input type="hidden" name="mid" value="{{ $mid }}" />
						<input type="hidden" name="error_return_url" value="{{ getRequestUriByServerEnviroment() }}" />
						<input type="hidden" name="service" value="{{ $sns->service }}" />
						<button type="submit" class="sl-btn sl-btn-small" aria-label="{{ $sns_name }} {{ $lang->sns_clear }}">{{ $lang->sns_clear }}</button>
					</form>
				@else
					<a href="{{ $sns->auth_url }}" class="sl-btn sl-btn-small sl-btn-primary" rel="nofollow" aria-label="{{ $sns_name }} {{ $lang->connection }}">{{ $lang->connection }}</a>
				@endif
			</div>
		</li>
	@endforeach
</ul>

@include('_footer')
