{{-- One same-origin document viewer, shared by both Filament panels. --}}
@once
<dialog id="file-preview-modal" aria-labelledby="file-preview-title" class="invman-file-preview">
    <header>
        <div class="invman-file-heading"><small>Pratinjau dokumen</small><h2 id="file-preview-title">File</h2></div>
        <button type="button" data-preview-close aria-label="Tutup pratinjau">✕</button>
    </header>
    <div data-preview-content role="region" aria-label="Isi pratinjau" aria-live="polite"></div>
    <footer>
        <small data-preview-meta></small>
        <div><a data-preview-direct target="_blank" rel="noopener noreferrer" hidden>Buka di Tab Baru</a><a data-preview-download download hidden>Unduh File</a><button type="button" data-preview-close>Tutup</button></div>
    </footer>
</dialog>
<style>
    #file-preview-modal:not([open]) { display:none!important; }
    #file-preview-modal { position:fixed; inset:0; margin:auto; padding:0; width:min(calc(100% - 1rem),80rem); height:min(calc(100dvh - 1rem),64rem); max-width:none; max-height:none; border:0; border-radius:1rem; background:#fff; color:#172033; box-shadow:0 24px 80px #0005; }
    #file-preview-modal[open] { display:flex; flex-direction:column; }
    #file-preview-modal::backdrop { background:#111827bb; backdrop-filter:blur(3px); }
    #file-preview-modal header,#file-preview-modal footer { display:flex; flex:none; align-items:center; justify-content:space-between; gap:.75rem; padding:.85rem 1rem; }
    #file-preview-modal header { border-bottom:1px solid #e5e7eb; }
    #file-preview-modal footer { border-top:1px solid #e5e7eb; flex-wrap:wrap; }
    #file-preview-modal .invman-file-heading { min-width:0; }
    #file-preview-title { overflow:hidden; text-overflow:ellipsis; white-space:nowrap; font-size:1rem; font-weight:700; margin:0; }
    #file-preview-modal small { color:#64748b; font-size:.75rem; }
    #file-preview-modal button,#file-preview-modal a { border:1px solid #d1d5db; border-radius:.5rem; padding:.5rem .8rem; font-size:.875rem; font-weight:600; cursor:pointer; text-decoration:none; }
    #file-preview-modal footer div { display:flex; align-items:center; gap:.5rem; flex-wrap:wrap; }
    #file-preview-modal footer button { background:#4338ca; border-color:#4338ca; color:white; }
    #file-preview-modal [data-preview-content] { flex:1; min-height:0; overflow:auto; background:#f1f5f9; padding:.75rem; display:flex; align-items:center; justify-content:center; }
    #file-preview-modal [data-preview-content] iframe { width:100%; height:100%; border:0; background:white; }
    #file-preview-modal [data-preview-content] img,#file-preview-modal [data-preview-content] video { max-width:100%; max-height:100%; object-fit:contain; }
    #file-preview-modal [data-preview-content] audio { width:min(100%,40rem); }
    #file-preview-modal [data-preview-content] pre { align-self:stretch; margin:0; width:100%; overflow:auto; white-space:pre-wrap; overflow-wrap:anywhere; font-size:.875rem; background:white; padding:1rem; border-radius:.5rem; }
    #file-preview-modal .invman-preview-message { max-width:30rem; text-align:center; background:white; padding:1.5rem; border-radius:.75rem; }
    #file-preview-modal [hidden] { display:none!important; }
    @media(min-width:640px) { #file-preview-modal { width:min(calc(100% - 3rem),80rem); height:min(calc(100dvh - 3rem),64rem); } }
</style>
<script>
(() => {
    const modal = document.getElementById('file-preview-modal');
    if (!modal || modal.dataset.bound) return;
    modal.dataset.bound = '1';
    document.body.appendChild(modal);
    const content = modal.querySelector('[data-preview-content]');
    const title = modal.querySelector('#file-preview-title');
    const meta = modal.querySelector('[data-preview-meta]');
    const download = modal.querySelector('[data-preview-download]');
    const direct = modal.querySelector('[data-preview-direct]');
    const limit = 20 * 1024 * 1024;
    let controller, objectUrl, opener, sequence = 0;
    const message = text => {
        const element = document.createElement('p');
        element.className = 'invman-preview-message';
        element.textContent = text;
        content.replaceChildren(element);
    };
    const cleanup = () => {
        controller?.abort();
        controller = null;
        content.replaceChildren();
        if (objectUrl) URL.revokeObjectURL(objectUrl);
        objectUrl = null;
    };
    // Only explicit first-party document routes; never intercept arbitrary storage
    // links, exports, signed URLs or external websites.
    const classify = url => {
        if (url.origin !== location.origin || url.username || url.password) return null;
        if (/\/tiket\/lampiran\/[0-9a-f-]+$/i.test(url.pathname) ||
            /\/files\/record\/[a-z-]+\/[0-9a-f-]+$/i.test(url.pathname) ||
            /\/files\/cash\/\d+\/\d+$/i.test(url.pathname) ||
            /\/files\/chat\/[0-9a-f-]+$/i.test(url.pathname)) return 'file';
        if (/\/(?:tiket\/[0-9a-f-]+\/perawatan\/pdf|pinjam\/bukti\/(?:item|room|vehicle)\/[0-9a-f-]+\/pdf|ruangan\/[0-9a-f-]+\/qrcode-a4)$/i.test(url.pathname)) return 'pdf';
        return null;
    };
    const nameFrom = (header, fallback) => {
        const encoded = header.match(/filename\*\s*=\s*UTF-8''([^;]+)/i);
        if (encoded) { try { return decodeURIComponent(encoded[1].trim()); } catch (_) {} }
        const plain = header.match(/filename\s*=\s*(?:"([^"]+)"|([^;]+))/i);
        return plain ? (plain[1] || plain[2]).trim() : fallback;
    };
    async function openPreview(raw, label) {
        let url;
        try { url = new URL(raw, location.href); } catch (_) { return; }
        const kind = classify(url);
        if (!kind) return;
        const id = ++sequence;
        cleanup();
        if (!modal.open) opener = document.activeElement;
        controller = new AbortController();
        const signal = controller.signal;
        const preview = new URL(url);
        const file = new URL(url);
        preview.searchParams.delete('download');
        if (kind === 'pdf') {
            preview.searchParams.set('preview', '1');
            file.searchParams.delete('preview');
        } else file.searchParams.set('download', '1');
        title.textContent = label || 'Dokumen';
        meta.textContent = 'Memuat...';
        download.hidden = true;
        download.removeAttribute('href');
        direct.hidden = true;
        direct.removeAttribute('href');
        message('Memuat pratinjau file...');
        if (!modal.open) {
            try { modal.showModal(); } catch (_) {
                cleanup();
                location.assign(preview.href);
                return;
            }
        }
        try {
            const response = await fetch(preview, { credentials:'same-origin', redirect:'error', cache:'no-store', signal });
            if (id !== sequence) return;
            if (!response.ok) throw new Error(response.status === 404 ? 'File tidak ditemukan atau Anda tidak memiliki akses.' : 'File tidak dapat dibuka. Periksa sesi dan izin Anda.');
            const mime = (response.headers.get('Content-Type') || '').split(';')[0].trim().toLowerCase();
            if (mime === 'text/html' || mime === 'application/xhtml+xml') throw new Error('Server mengembalikan halaman, bukan dokumen.');
            title.textContent = nameFrom(response.headers.get('Content-Disposition') || '', label || 'Dokumen');
            meta.textContent = (mime || 'FILE') + ' · Akses sesuai kewenangan';
            download.href = file.href;
            download.hidden = false;
            const images = ['image/jpeg','image/png','image/gif','image/webp','image/bmp','image/avif'];
            const videos = ['video/mp4','video/webm','video/ogg','video/quicktime'];
            const audio = ['audio/mpeg','audio/wav','audio/ogg','audio/mp4','audio/flac','audio/aac'];
            const texts = ['text/plain','text/csv','text/markdown','application/json','application/xml','text/xml'];
            if (![...images,...videos,...audio,...texts,'application/pdf'].includes(mime)) {
                await response.body?.cancel();
                message('Format ini tidak dapat dipratinjau. Gunakan Unduh File untuk membukanya. Dokumen tidak dikirim ke layanan eksternal.');
                return;
            }
            if (mime === 'application/pdf' || images.includes(mime) || videos.includes(mime) || audio.includes(mime)) {
                direct.href = preview.href;
                direct.hidden = false;
            }
            if (mime === 'application/pdf') {
                meta.textContent = 'PDF · Jika pratinjau kosong, pilih Buka di Tab Baru atau Unduh File.';
            }
            if (Number(response.headers.get('Content-Length')) > limit) {
                await response.body?.cancel();
                message('File terlalu besar untuk pratinjau. Gunakan Unduh File.');
                return;
            }
            // Stream with a size ceiling, including responses without Content-Length.
            const reader = response.body.getReader();
            const chunks = [];
            let size = 0;
            for (;;) {
                const {done,value} = await reader.read();
                if (done) break;
                size += value.byteLength;
                if (size > limit) { await reader.cancel(); if (id === sequence) message('File terlalu besar untuk pratinjau. Gunakan Unduh File.'); return; }
                chunks.push(value);
            }
            if (id !== sequence) return;
            const blob = new Blob(chunks, {type:mime});
            if (texts.includes(mime)) {
                const text = await blob.text();
                if (id !== sequence) return;
                const pre = document.createElement('pre');
                pre.textContent = text;
                content.replaceChildren(pre);
                return;
            }
            objectUrl = URL.createObjectURL(blob);
            const element = document.createElement(images.includes(mime) ? 'img' : videos.includes(mime) ? 'video' : audio.includes(mime) ? 'audio' : 'iframe');
            element.src = objectUrl;
            element.title = title.textContent;
            if (element.tagName === 'IMG') element.alt = title.textContent;
            if (['VIDEO','AUDIO'].includes(element.tagName)) element.controls = true;
            if (element.tagName === 'IFRAME') element.referrerPolicy = 'no-referrer';
            element.addEventListener('error', () => { if (id === sequence) message('Pratinjau gagal ditampilkan. Gunakan Unduh File.'); }, {once:true});
            content.replaceChildren(element);
        } catch (error) {
            if (id === sequence && error.name !== 'AbortError') {
                download.hidden = true;
                direct.hidden = true;
                meta.textContent = '';
                message(error instanceof TypeError ? 'File tidak dapat diakses. Periksa koneksi atau sesi login Anda.' : (error.message || 'File tidak dapat diakses.'));
            }
        }
    }
    document.addEventListener('click', event => {
        const link = event.target instanceof Element ? event.target.closest('a[href]') : null;
        if (!link || link.hasAttribute('download') || link.hasAttribute('data-preview-direct') || event.ctrlKey || event.metaKey || event.shiftKey || event.altKey) return;
        let url;
        try { url = new URL(link.href, location.href); } catch (_) { return; }
        const kind = classify(url);
        if (!kind || url.searchParams.get('download') === '1' || (kind === 'pdf' && url.searchParams.get('preview') !== '1')) return;
        event.preventDefault();
        event.stopPropagation();
        openPreview(url.href, link.dataset.fileName || link.textContent.trim());
    }, true);
    modal.querySelectorAll('[data-preview-close]').forEach(button => button.addEventListener('click', () => modal.close()));
    modal.addEventListener('close', () => { ++sequence; cleanup(); if (opener?.isConnected) opener.focus(); });
    modal.addEventListener('click', event => { if (event.target === modal) {
        const r = modal.getBoundingClientRect();
        if (event.clientX < r.left || event.clientX > r.right || event.clientY < r.top || event.clientY > r.bottom) modal.close();
    }});
    window.addEventListener('file-preview:open', event => {
        if (event.detail?.url) openPreview(event.detail.url, event.detail.name);
    });
})();
</script>
@endonce
