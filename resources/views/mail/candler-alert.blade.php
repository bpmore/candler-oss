<!doctype html><html lang="en"><body style="font-family:Arial,sans-serif;color:#202820;line-height:1.6;max-width:720px;margin:auto;padding:24px">
<h1>{{ $messageData['title'] }}</h1><p>{{ $messageData['notice'] }}</p>
@foreach(collect($messageData['items'])->groupBy('asset_id') as $assetId=>$items)
<h2>{{ $items->first()['asset'] }}</h2>@foreach($items as $item)<div style="padding:12px 0;border-bottom:1px solid #bbb">
<p><strong>{{ $item['severity'] }}@if($item['kev']) · KEV: known exploited @endif</strong></p>
<p>{{ implode(', ',$item['cves']?:[$item['advisory']]) }}<br>{{ $item['component'] }} {{ $item['version'] }}</p>
<p>{{ $item['title'] }}</p><p><a href="{{ $item['url'] }}">View finding in Candler</a></p>
<div style="font-size:13px;overflow-wrap:anywhere">
<p><strong>Source: {{ $item['source']['name'] }}</strong>@if($item['source']['url']) · <a href="{{ $item['source']['url'] }}">Original source record</a>@endif</p>
@if($item['source']['message'])<p>{{ $item['source']['message'] }}</p>@endif
@forelse($item['source']['notices'] as $sourceNotice)
@if($sourceNotice['notice'])<p>{{ $sourceNotice['notice'] }}</p>@endif
@if($sourceNotice['license'])<p style="white-space:pre-wrap">{{ $sourceNotice['license'] }}</p>@endif
@if($sourceNotice['license_url'])<p><a href="{{ $sourceNotice['license_url'] }}">Source license and terms</a></p>@endif
@empty<p>No license notice supplied in this record. Review the source terms.</p>@endforelse
</div>
</div>@endforeach @endforeach
</body></html>
