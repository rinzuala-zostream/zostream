<ol class="partner-activity-list">
    @forelse($activityItems as $audit)
    <li><span class="partner-activity-mark" aria-hidden="true">{{ str_starts_with($audit->action, 'settlement_') ? '₹' : '·' }}</span><div><strong>{{ ucfirst(str_replace('_', ' ', $audit->action)) }}</strong><p>{{ $audit->description() }}</p><small>{{ $audit->actor_name ?? 'System' }}</small></div><time datetime="{{ $audit->created_at->toIso8601String() }}">{{ $audit->created_at->format('d M Y') }}<span>{{ $audit->created_at->format('H:i') }}</span></time></li>
    @empty<li class="partner-activity-empty">No partner activity yet. Service renewals and settlement updates will appear here.</li>@endforelse
</ol>
