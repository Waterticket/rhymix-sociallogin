{{-- 애플 키 파일에 웹으로 접근할 수 있는지 브라우저에서 확인한 결과와 이동 버튼. 접근할 수 없으면 표시하지 않음 --}}
@if ($is_apple_file_checkable)
	<form action="./" method="post" class="sla-notice" role="alert" id="apple_file_check" hidden>
		<input type="hidden" name="module" value="sociallogin" />
		<input type="hidden" name="act" value="procSocialloginAdminMoveAppleFile" />
		@foreach (['exposed', 'unknown'] as $result)
			<div data-result="{{ $result }}" hidden>
				<strong>{{ $lang->{'apple_file_' . $result} }}</strong>
				<p>{{ $lang->{'about_apple_file_' . $result} }}</p>
				@if ($is_apple_file_movable)
					<p>{{ $lang->about_move_apple_file }}</p>
					<button type="submit" class="sla-btn is-danger">{{ $lang->cmd_move_apple_file }}</button>
				@elseif ($result === 'exposed')
					<p>{{ $lang->about_block_apple_file }}</p>
				@endif
			</div>
		@endforeach
	</form>
@endif
