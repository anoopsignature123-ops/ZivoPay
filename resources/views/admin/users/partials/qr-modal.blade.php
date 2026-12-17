<!-- Admin User P2P QR Preview Modal -->
<div id="userQrModal" class="fixed inset-0 z-50 hidden bg-black/85 backdrop-blur-sm flex items-center justify-center p-4" onclick="if (event.target === this) closeUserQrModal()">
    <div class="w-full max-w-md p-6 rounded-3xl border-2 border-emerald-500/60 shadow-[0_0_50px_rgba(0,0,0,0.95)] space-y-5 relative text-white" style="background-color: #042718 !important; opacity: 1 !important;">
        <button type="button" onclick="closeUserQrModal()" aria-label="Close QR Modal" class="absolute top-4 right-4 text-neutral-400 hover:text-white transition">
            <i data-lucide="x" class="w-5 h-5"></i>
        </button>

        <div class="space-y-1 pr-6">
            <span class="px-2.5 py-0.5 rounded-full bg-emerald-500/20 text-emerald-400 font-extrabold text-[10px] uppercase border border-emerald-500/40">P2P QR CODE</span>
            <h3 id="qrModalUserName" class="text-lg font-black text-white tracking-tight">Loading...</h3>
            <p id="qrModalUserCode" class="text-xs font-mono text-emerald-400"></p>
        </div>

        <div id="qrModalLoading" class="py-12 text-center text-xs font-bold text-emerald-300">
            Generating / loading QR code...
        </div>

        <div id="qrModalError" class="hidden p-4 rounded-xl bg-rose-500/20 border border-rose-500/40 text-rose-300 text-xs font-bold"></div>

        <div id="qrModalBody" class="hidden space-y-4">
            <div class="bg-white p-4 rounded-2xl flex items-center justify-center shadow-inner mx-auto w-fit">
                <img id="qrModalImage" src="" alt="User P2P QR Code" class="w-52 h-52 object-contain">
            </div>

            <div class="space-y-1.5">
                <span class="block text-[10px] font-bold text-neutral-400 uppercase tracking-wider">Signed QR Data (For App / API Scan):</span>
                <div class="flex items-center gap-2">
                    <input type="text" id="qrModalPayload" readonly class="w-full px-3 py-2 rounded-xl bg-[#01140c] border border-emerald-500/40 text-emerald-300 font-mono text-[11px] focus:outline-none">
                    <button type="button" onclick="copyQrPayload()" class="px-3 py-2 rounded-xl bg-emerald-500/20 hover:bg-emerald-500/30 border border-emerald-500/40 text-emerald-300 font-bold text-xs shrink-0 transition">
                        Copy
                    </button>
                </div>
            </div>

            <div class="flex gap-3 pt-1">
                <button type="button" onclick="closeUserQrModal()" class="flex-1 py-2.5 rounded-xl bg-neutral-800 text-neutral-300 font-bold text-xs hover:bg-neutral-700 transition">
                    Close
                </button>
                <a id="qrModalDownload" href="#" download="" class="flex-1 py-2.5 rounded-xl bg-emerald-500 text-black font-black text-xs uppercase text-center hover:bg-emerald-400 transition shadow-lg">
                    Download PNG
                </a>
            </div>
        </div>
    </div>
</div>

<script>
function openUserQrModal(endpointUrl) {
    const modal = document.getElementById('userQrModal');
    const loading = document.getElementById('qrModalLoading');
    const errorBox = document.getElementById('qrModalError');
    const body = document.getElementById('qrModalBody');

    document.getElementById('qrModalUserName').innerText = 'Loading...';
    document.getElementById('qrModalUserCode').innerText = '';
    loading.classList.remove('hidden');
    errorBox.classList.add('hidden');
    body.classList.add('hidden');
    modal.classList.remove('hidden');

    fetch(endpointUrl, {
        headers: {
            'Accept': 'application/json',
            'X-Requested-With': 'XMLHttpRequest'
        }
    })
    .then(async (response) => {
        const data = await response.json();
        if (!response.ok || !data.success) {
            throw new Error(data.message || 'Unable to load user QR code.');
        }

        document.getElementById('qrModalUserName').innerText = data.user.name || 'Member';
        document.getElementById('qrModalUserCode').innerText = data.user.referral_code || '';
        document.getElementById('qrModalImage').src = data.qr_url + '?t=' + Date.now();
        document.getElementById('qrModalPayload').value = data.qr_payload || '';

        const downloadLink = document.getElementById('qrModalDownload');
        downloadLink.href = data.qr_url;
        downloadLink.download = (data.user.referral_code || 'user') + '-p2p-qr.png';

        loading.classList.add('hidden');
        body.classList.remove('hidden');
    })
    .catch((err) => {
        loading.classList.add('hidden');
        errorBox.innerText = err.message || 'Failed to load QR code.';
        errorBox.classList.remove('hidden');
    });
}

function closeUserQrModal() {
    document.getElementById('userQrModal').classList.add('hidden');
}

function copyQrPayload() {
    const input = document.getElementById('qrModalPayload');
    navigator.clipboard.writeText(input.value).then(() => {
        alert('QR payload copied to clipboard!');
    }).catch(() => {
        input.select();
        document.execCommand('copy');
        alert('QR payload copied to clipboard!');
    });
}

document.addEventListener('keydown', function (event) {
    if (event.key === 'Escape') {
        const modal = document.getElementById('userQrModal');
        if (modal && !modal.classList.contains('hidden')) {
            closeUserQrModal();
        }
    }
});
</script>
