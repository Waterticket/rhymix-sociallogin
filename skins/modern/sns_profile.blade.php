@include('_header')

<header class="sl-header">
	<h1>{{ $lang->sns_profile }}</h1>
	<p>{{ $member_info->nick_name }}</p>
</header>

<ul class="sl-list">
	@forelse ($sns_services ?: [] as $sns)
		<li class="sl-item">
			@include('_icon', ['service' => $sns->service])
			<div class="sl-item-body">
				<strong>{{ $sociallogin_names[$sns->service] ?? ucfirst($sns->service) }}</strong>
				@if (preg_match('!^https?://!i', $sns->profile_url ?? ''))
					<a href="{{ $sns->profile_url }}" target="_blank" rel="noopener noreferrer">{{ $sns->profile_name }}</a>
				@else
					<span class="sl-muted">{{ $sns->profile_name }}</span>
				@endif
			</div>
		</li>
	@empty
		<li class="sl-empty">연결된 SNS 계정이 없습니다.</li>
	@endforelse
</ul>

@include('_footer')
