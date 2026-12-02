@if(session('message'))<p class="ledger-notice" role="status">{{ session('message') }}</p>@endif
@if($errors->any())<div class="ledger-error" role="alert"><p>Some details need fixing.</p><ul>@foreach($errors->all() as $error)<li>{{ $error }}</li>@endforeach</ul></div>@endif
@if(session('importRows'))<details class="ledger-notice" open><summary>CSV row results</summary><ul>@foreach(session('importRows') as $row)<li>Case {{ $row['case_id'] }}: {{ $row['status'] }}{{ isset($row['reason']) ? ' ('.$row['reason'].')' : '' }}</li>@endforeach</ul></details>@endif
