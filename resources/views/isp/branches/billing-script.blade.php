<script>
document.querySelectorAll('[data-billing-settings]').forEach(function (settings) {
    const form = settings.closest('form');
    const type = settings.querySelector('[data-billing-type]');
    const fields = settings.querySelector('[data-bandwidth-fields]');
    const inputs = Array.from(fields.querySelectorAll('input'));
    const subFields = settings.querySelector('[data-sub-branch-fields]');
    const shareFields = ['operator_percentage', 'ott_deduction'].map(name => form.querySelector('[name="' + name + '"]')).filter(Boolean);
    function refresh() {
        const bandwidth = type.value === 'bandwidth_only';
        const subBranch = type.value === 'sub_branch';
        fields.hidden = !bandwidth;
        inputs.forEach(input => { input.disabled = !bandwidth; input.required = bandwidth; });
        shareFields.forEach(input => { input.disabled = bandwidth || subBranch; input.closest('label').hidden = bandwidth || subBranch; });
        if (subFields) {
            subFields.hidden = !subBranch;
            subFields.querySelectorAll('input, select').forEach(input => { input.disabled = !subBranch; input.required = subBranch; });
        }
        const amount = Number(form.elements.bandwidth_mbps.value) * Number(form.elements.bandwidth_rate.value);
        const gst = amount * Number(form.elements.bandwidth_gst.value) / 100;
        settings.querySelector('[data-bandwidth-preview]').textContent = 'Monthly: ₹' + amount.toFixed(2) + ' + GST ₹' + gst.toFixed(2) + ' = ₹' + (amount + gst).toFixed(2);
    }
    type.addEventListener('change', refresh);
    inputs.forEach(input => input.addEventListener('input', refresh));
    refresh();
});
</script>
