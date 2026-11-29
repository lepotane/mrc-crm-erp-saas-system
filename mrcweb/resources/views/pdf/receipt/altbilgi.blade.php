<div class="foot center" data-blok="altbilgi" data-idx="{{ $idx ?? 0 }}">
  @if($party && isset($balanceBefore, $balanceAfter))
  <div class="bakiye" style="text-align:left;margin:4px 0 6px;">
    <div>{{ __('Önceki cari bakiye') }}: {{ $money($balanceBefore) }} {{ $document->currency_code }}</div>
    <div><b>{{ __('Belge sonrası cari bakiye') }}: {{ $money($balanceAfter) }} {{ $document->currency_code }}</b></div>
  </div>
  @endif
  @if(! empty($altbilgi))
  {{ $altbilgi }}
  @else
  {{ __('Bizi tercih ettiğiniz için teşekkürler.') }}<br>
  {{ __('Bu fiş mali belge yerine geçmez.') }}
  @endif
</div>
