<dl style="display: grid; gap: 0.75rem; overflow-wrap: anywhere">
    @foreach (['plan_markdown' => 'Plan', 'summary' => 'Summary', 'reason' => 'Reason'] as $field => $label)
        @if (filled($result[$field] ?? null))
            <div>
                <dt><strong>{{ $label }}</strong></dt>
                <dd style="white-space: pre-wrap">{{ $result[$field] }}</dd>
            </div>
        @endif
    @endforeach
    @if (! empty($result['checks']))
        <div>
            <dt><strong>Checks</strong></dt>
            <dd>
                <ul style="list-style: disc; padding-inline-start: 1.25rem">
                    @foreach ($result['checks'] as $check)
                        <li>{{ $check }}</li>
                    @endforeach
                </ul>
            </dd>
        </div>
    @endif
    @if (! empty($result['links']))
        <div>
            <dt><strong>Links</strong></dt>
            <dd>
                <ul style="list-style: disc; padding-inline-start: 1.25rem">
                    @foreach ($result['links'] as $link)
                        <li><a href="{{ $link }}" target="_blank" rel="noopener noreferrer" style="text-decoration: underline">{{ $link }}</a></li>
                    @endforeach
                </ul>
            </dd>
        </div>
    @endif
</dl>
