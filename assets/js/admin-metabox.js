document.addEventListener('DOMContentLoaded', function () {
    document.querySelectorAll('.rebiz-ib-regenerate').forEach(function (btn) {
        btn.addEventListener('click', function () {
            var mode = btn.dataset.mode || 'create';

            // Force-issuing a NEW invoice supersedes the old one — warn first.
            if (mode === 'new') {
                var warning = 'Naozaj vystaviť NOVÚ faktúru?\n\n'
                    + 'Pôvodná faktúra zostáva na Faktúry online a dobropis sa NEVYTVÁRA automaticky.\n'
                    + 'Pôvodný doklad musíte daňovo vysporiadať dobropisom.';
                if (!window.confirm(warning)) {
                    return;
                }
            }

            // Sending an e-invoice despite warnings is final (one send per document).
            if (mode === 'einv_send_force') {
                if (!window.confirm('Odoslať e-faktúru aj s upozorneniami?\n\nKaždý doklad sa dá odoslať iba raz; opravy sa riešia opravným dokladom.')) {
                    return;
                }
            }

            var label = btn.textContent;
            btn.disabled = true;
            btn.textContent = 'Spracovávam...';
            fetch(ajaxurl, {
                method: 'POST',
                headers: {'Content-Type': 'application/x-www-form-urlencoded'},
                body: new URLSearchParams({
                    action: 'rebiz_ib_regenerate_invoice',
                    order_id: btn.dataset.order,
                    mode: mode,
                    nonce: btn.dataset.nonce
                })
            })
            .then(function (r) { return r.json(); })
            .then(function (data) {
                alert(data.success ? data.data : 'Chyba: ' + data.data);
                // E-invoice actions store their state even on failure — reload to show it.
                if (data.success || mode.indexOf('einv_') === 0) location.reload();
                else {
                    btn.disabled = false;
                    btn.textContent = label;
                }
            })
            .catch(function () {
                btn.disabled = false;
                btn.textContent = label;
            });
        });
    });
});

