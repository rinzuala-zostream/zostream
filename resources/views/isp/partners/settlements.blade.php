<div class="partner-settlement-layout {{ $canSubmit ? 'with-entry' : '' }}">
    @if($canSubmit)
    <aside class="partner-panel partner-settlement-entry">
        <header class="partner-panel-head"><div><span class="partner-eyebrow">B → A PAYMENT</span><h3>Submit a settlement</h3><p>Record money you have already paid to {{ $branch->parentBranch?->name }}.</p></div></header>
        <div class="partner-available"><small>Available to submit</small><strong>₹{{ number_format($availableSettlement, 2) }}</strong><span>Pending submissions are already reserved.</span></div>
        <form method="POST" action="{{ route('isp.partners.settlements.submit', $branch) }}" class="partner-form-stack">
            @csrf<fieldset @disabled($availableSettlement <= 0)>
                <label class="partner-field"><span>Amount paid to A (₹)</span><input name="amount" type="number" min="0.01" max="{{ $availableSettlement }}" step="0.01" inputmode="decimal" required placeholder="0.00"></label>
                <label class="partner-field"><span>Payment reference</span><input name="reference" required maxlength="255" placeholder="Bank transfer or cash receipt reference"></label>
                <button class="button primary">Submit for confirmation <span aria-hidden="true">→</span></button>
            </fieldset>
        </form>
        <p class="partner-footnote">{{ $availableSettlement <= 0 ? 'No unreserved balance is available to submit.' : 'Your balance reduces only after A confirms receipt.' }} Sharing debt does not automatically block internet.</p>
    </aside>
    @endif
    <section class="partner-panel">
        <header class="partner-panel-head"><div><span class="partner-eyebrow">SETTLEMENT REGISTER</span><h3>Payments & confirmations</h3><p>Confirmed amounts settle the oldest unpaid service shares first.</p></div>@if($pendingCount)<span class="partner-badge warning">{{ $pendingCount }} to review</span>@endif</header>
        <form method="GET" action="{{ route('isp.partners.index') }}" class="partner-search-bar">
            <input type="hidden" name="branch_id" value="{{ $branch->id }}"><input type="hidden" name="month" value="{{ $month }}"><input type="hidden" name="view" value="settlements">
            <label class="partner-field"><span>Settlement status</span><select name="settlement_status"><option value="">All settlements</option>@foreach(['pending' => 'Awaiting confirmation', 'confirmed' => 'Confirmed', 'rejected' => 'Rejected'] as $value => $label)<option value="{{ $value }}" @selected(request('settlement_status') === $value)>{{ $label }}</option>@endforeach</select></label><button class="button secondary">Filter</button>
        </form>
        <div class="partner-settlement-list">
        @forelse($settlements as $settlement)
            <article class="partner-settlement-row">
                <div class="partner-settlement-top"><div><strong class="partner-money">₹{{ number_format($settlement->amount, 2) }}</strong><small>{{ $settlement->reference }}</small></div><span class="partner-badge {{ ['pending' => 'warning', 'confirmed' => 'success', 'rejected' => 'danger'][$settlement->status] ?? 'neutral' }}">{{ $settlement->status === 'pending' ? 'Awaiting confirmation' : ucfirst($settlement->status) }}</span></div>
                <div class="partner-settlement-meta"><span>Submitted {{ $settlement->created_at->format('d M Y · H:i') }}</span>@if($settlement->reviewed_at)<span>Reviewed {{ $settlement->reviewed_at->format('d M Y · H:i') }}</span>@endif</div>
                @if($settlement->review_note)<p class="partner-review-note">{{ $settlement->review_note }}</p>@endif
                @if($canManage && $settlement->status === 'pending')
                <details class="partner-review"><summary>Review settlement <span aria-hidden="true">⌄</span></summary>
                    <form method="POST" action="{{ route('isp.partners.settlements.review', $settlement) }}" class="partner-form-stack" data-settlement-review data-confirm="Save this settlement review?">
                        @csrf<label class="partner-field"><span>Decision</span><select name="status" required><option value="">Choose a decision</option><option value="confirmed">Confirm money received</option><option value="rejected">Reject settlement</option></select></label>
                        <label class="partner-field"><span>Review note <small>Required when rejecting</small></span><input name="review_note" maxlength="500"></label><button class="button primary">Save review</button>
                    </form>
                </details>
                @endif
            </article>
        @empty<div class="partner-empty compact"><span aria-hidden="true">₹</span><h3>{{ request()->filled('settlement_status') ? 'No settlements match this status' : 'No settlements yet' }}</h3><p>Submissions and confirmation history will appear here.</p></div>@endforelse
        </div>
        {{ $settlements->onEachSide(1)->links('isp.partials.pagination') }}
    </section>
</div>
