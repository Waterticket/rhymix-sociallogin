<div class="sl-field">
	<label for="{{ $formTag->name }}" class="sl-label">{!! $formTag->title !!}</label>
	<div class="sl-control">
		@if ($formTag->name === 'signature')
			<input type="hidden" name="signature" value="" />
			{!! $editor !!}
		@else
			{!! $formTag->inputTag !!}
		@endif
	</div>
</div>
