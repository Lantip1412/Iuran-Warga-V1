/**
 * Berkas: assets/js/script.js
 * Fungsi: Logika antarmuka sisi klien tanpa pustaka eksternal (vanilla JS):
 *         - Sistem notifikasi toast aksesibel (Popover API + fallback, jeda saat hover/fokus)
 *         - Modal konfirmasi penghapusan/pembatalan
 *         - Validasi input angka, kalkulator pembayaran borongan langsung, dan filter laporan
 */

// Deteksi dukungan Popover API modern agar toast tampil pada lapisan teratas (top layer)
const SUPPORTS_POPOVER = Object.hasOwn(HTMLElement.prototype, 'popover');

// Durasi tampil notifikasi otomatis (dalam milidetik) sesuai jenis pesan
const TOAST_DURATIONS_MS = {
    short: 5000,      // Konfirmasi singkat (success / info): 5 detik
    alert: 8000,      // Pesan galat / peringatan 1-2 kalimat: 8 detik
    detailed: 60000,  // Notifikasi pembayaran parsial / uang kembalian: 60 detik (1 menit)
};

// Pengelola notifikasi toast (pembuatan wadah, pembaca layar, pewaktu jeda/lanjut, dan penutupan)
const Toast = {
    counter: 0,

    // Menentukan durasi tampil toast berdasarkan tipe pesan dan tanda persistent
    resolveDuration(type, config = {}) {
        if (typeof config.duration === 'number' && config.duration > 0) {
            return config.duration;
        }
        if (Boolean(config.persistent)) {
            return TOAST_DURATIONS_MS.detailed;
        }
        if (type === 'error' || type === 'warning') {
            return TOAST_DURATIONS_MS.alert;
        }
        return TOAST_DURATIONS_MS.short;
    },

    init() {
        if (!document.getElementById('toast-container')) {
            const container = document.createElement('div');
            container.id = 'toast-container';
            container.setAttribute('role', 'region');
            container.setAttribute('aria-label', 'Notifikasi');
            document.body.appendChild(container);
        }

        if (!document.getElementById('sr-announcer')) {
            const label = document.createElement('p');
            label.className = 'sr-only';
            label.textContent = 'Pengumuman notifikasi';

            const liveRegion = document.createElement('div');
            liveRegion.id = 'sr-announcer';
            liveRegion.className = 'sr-only';
            liveRegion.setAttribute('aria-live', 'polite');
            liveRegion.setAttribute('aria-atomic', 'true');

            document.body.appendChild(label);
            document.body.appendChild(liveRegion);
        }
    },

    // Mengumumkan pesan notifikasi ke pembaca layar (ariaNotify modern dengan fallback aria-live)
    announce(text, priority = 'normal') {
        if (typeof document.ariaNotify === 'function') {
            document.ariaNotify(text, { priority });
            return;
        }
        const liveRegion = document.getElementById('sr-announcer');
        if (liveRegion) {
            liveRegion.setAttribute('aria-live', priority === 'high' ? 'assertive' : 'polite');
            liveRegion.textContent = '';
            window.requestAnimationFrame(() => {
                liveRegion.textContent = text;
            });
        }
    },

    // Menampilkan kotak notifikasi baru lengkap dengan daftar rincian opsional dan tombol tutup
    show(message, type = 'success', options = {}) {
        this.init();

        // Kompatibilitas mundur jika argumen ke-3 berupa angka durasi
        const config = typeof options === 'number' ? { duration: options } : (options || {});
        const allowedTypes = ['success', 'error', 'info', 'warning'];
        const safeType = allowedTypes.includes(type) ? type : 'info';
        const duration = this.resolveDuration(safeType, config);
        const details = Array.isArray(config.details) ? config.details : [];

        const container = document.getElementById('toast-container');

        const previousFocus = document.activeElement instanceof HTMLElement ? document.activeElement : null;
        const toastId = `toast-item-${++this.counter}`;

        const toast = document.createElement('div');
        toast.id = toastId;
        toast.className = `toast toast-${safeType}${details.length > 0 ? ' toast-detailed' : ''}`;
        if (SUPPORTS_POPOVER) {
            toast.setAttribute('popover', 'manual');
        }

        const body = document.createElement('div');
        body.className = 'toast-body';

        const title = document.createElement('div');
        title.className = 'toast-title';
        title.textContent = message;
        body.appendChild(title);

        if (details.length > 0) {
            const list = document.createElement('ul');
            list.className = 'toast-details';
            details.forEach((line) => {
                const li = document.createElement('li');
                li.textContent = String(line);
                if (String(line).toLowerCase().startsWith('uang kembalian:')) {
                    li.className = 'toast-detail-highlight';
                }
                list.appendChild(li);
            });
            body.appendChild(list);
        }

        const closeBtn = document.createElement('button');
        closeBtn.type = 'button';
        closeBtn.className = 'toast-close';
        closeBtn.setAttribute('aria-label', 'Tutup notifikasi');
        closeBtn.textContent = '\u00D7';

        if (SUPPORTS_POPOVER) {
            closeBtn.setAttribute('popovertarget', toastId);
            closeBtn.setAttribute('popovertargetaction', 'hide');
        } else {
            closeBtn.addEventListener('click', () => this.remove(toast, previousFocus));
        }

        toast.appendChild(body);
        toast.appendChild(closeBtn);
        container.appendChild(toast);

        let dismissTimer = null;
        let remainingMs = duration;
        let timerStartedAt = 0;
        let isHovered = false;
        let isFocused = false;

        const clearTimer = () => {
            if (dismissTimer !== null) {
                window.clearTimeout(dismissTimer);
                dismissTimer = null;
            }
        };

        const pauseTimer = () => {
            if (dismissTimer !== null) {
                const elapsed = Date.now() - timerStartedAt;
                remainingMs = Math.max(1500, remainingMs - elapsed);
                clearTimer();
            }
        };

        const resumeTimer = () => {
            if (isHovered || isFocused || dismissTimer !== null || !toast.parentNode) {
                return;
            }
            timerStartedAt = Date.now();
            dismissTimer = window.setTimeout(() => {
                dismissTimer = null;
                if (isHovered || isFocused || toast.contains(document.activeElement)) {
                    return;
                }
                this.remove(toast, previousFocus);
            }, remainingMs);
        };

        if (SUPPORTS_POPOVER) {
            toast.addEventListener('toggle', (event) => {
                if (event.newState === 'closed') {
                    clearTimer();
                    this.cleanupClosedToast(toast, previousFocus);
                }
            });
            toast.showPopover();
            this.repositionPopovers();
        }

        // Jeda otomatis saat kursor diarahkan (hover) atau fokus berada di dalam kotak notifikasi
        toast.addEventListener('mouseenter', () => {
            isHovered = true;
            pauseTimer();
        });
        toast.addEventListener('mouseleave', () => {
            isHovered = false;
            resumeTimer();
        });
        toast.addEventListener('focusin', () => {
            isFocused = true;
            pauseTimer();
        });
        toast.addEventListener('focusout', (event) => {
            const nextTarget = event.relatedTarget;
            isFocused = nextTarget instanceof Node && toast.contains(nextTarget);
            if (!isFocused) {
                resumeTimer();
            }
        });
        resumeTimer();

        const announcement = details.length > 0
            ? `${message} ${details.join('. ')}`
            : message;
        this.announce(announcement, (safeType === 'error' || safeType === 'warning') ? 'high' : 'normal');
    },

    repositionPopovers() {
        if (!SUPPORTS_POPOVER) {
            return;
        }
        const openToasts = document.querySelectorAll('#toast-container > .toast[popover]:popover-open');
        let offsetTop = 20;
        openToasts.forEach((el) => {
            el.style.top = `${offsetTop}px`;
            offsetTop += el.offsetHeight + 12;
        });
    },

    cleanupClosedToast(toast, previousFocus) {
        const hadFocus = toast.contains(document.activeElement);
        const container = document.getElementById('toast-container');

        if (toast.parentNode) {
            toast.parentNode.removeChild(toast);
        }
        this.repositionPopovers();

        if (hadFocus && container) {
            const nextCloseBtn = container.querySelector('.toast .toast-close');
            if (nextCloseBtn instanceof HTMLElement) {
                nextCloseBtn.focus();
            } else if (previousFocus && document.contains(previousFocus)) {
                previousFocus.focus();
            }
        }
    },

    remove(toast, previousFocus = null) {
        if (!toast.parentNode || toast.dataset.removing === '1') {
            return;
        }
        toast.dataset.removing = '1';

        if (SUPPORTS_POPOVER) {
            try {
                if (toast.matches(':popover-open')) {
                    toast.hidePopover();
                    return;
                }
            } catch (_) {
                // Lanjutkan cleanup manual
            }
            this.cleanupClosedToast(toast, previousFocus);
            return;
        }

        const reducedMotion = window.matchMedia('(prefers-reduced-motion: reduce)').matches;
        if (reducedMotion) {
            this.cleanupClosedToast(toast, previousFocus);
            return;
        }

        toast.style.animation = 'fadeOut 0.35s ease-in forwards';
        toast.addEventListener('animationend', () => {
            this.cleanupClosedToast(toast, previousFocus);
        }, { once: true });
    },
};

// Modal konfirmasi umum untuk formulir penghapusan warga, pembayaran, dan pengaturan laporan
const CustomModal = {
    overlay: null,
    msgEl: null,
    activeCallback: null,

    init() {
        if (this.overlay) {
            return;
        }

        const overlay = document.createElement('div');
        overlay.id = 'modal-confirm';
        overlay.className = 'modal-overlay';
        overlay.setAttribute('role', 'dialog');
        overlay.setAttribute('aria-modal', 'true');

        const content = document.createElement('div');
        content.className = 'modal-content';

        const title = document.createElement('h3');
        title.textContent = 'Konfirmasi Hapus';

        const msgEl = document.createElement('p');
        msgEl.id = 'modal-message';

        const footer = document.createElement('div');
        footer.className = 'modal-footer';

        const cancelBtn = document.createElement('button');
        cancelBtn.type = 'button';
        cancelBtn.id = 'modal-cancel';
        cancelBtn.className = 'btn btn-warning';
        cancelBtn.textContent = 'Batal';

        const confirmBtn = document.createElement('button');
        confirmBtn.type = 'button';
        confirmBtn.id = 'modal-confirm-btn';
        confirmBtn.className = 'btn btn-danger';
        confirmBtn.textContent = 'Ya, Hapus';

        footer.appendChild(cancelBtn);
        footer.appendChild(confirmBtn);
        content.appendChild(title);
        content.appendChild(msgEl);
        content.appendChild(footer);
        overlay.appendChild(content);
        document.body.appendChild(overlay);

        const close = (result) => {
            overlay.classList.remove('active');
            const cb = this.activeCallback;
            this.activeCallback = null;
            if (typeof cb === 'function') {
                cb(result);
            }
        };

        confirmBtn.addEventListener('click', () => close(true));
        cancelBtn.addEventListener('click', () => close(false));
        overlay.addEventListener('click', (e) => {
            if (e.target === overlay) {
                close(false);
            }
        });
        document.addEventListener('keydown', (e) => {
            if (e.key === 'Escape' && overlay.classList.contains('active')) {
                close(false);
            }
        });

        this.overlay = overlay;
        this.msgEl = msgEl;
    },

    confirm(message, callback) {
        this.init();
        this.msgEl.textContent = message;
        this.activeCallback = callback;
        this.overlay.classList.add('active');
    },
};

// Membaca pesan kilat (flash message) yang dikirim server melalui elemen #flash-data
function initFlashToast() {
    Toast.init();
    const flashEl = document.getElementById('flash-data');
    if (flashEl) {
        const status = flashEl.dataset.status || 'info';
        const message = flashEl.dataset.message || '';
        const persistent = flashEl.dataset.persistent === '1';
        let details = [];
        if (flashEl.dataset.details) {
            try {
                const parsed = JSON.parse(flashEl.dataset.details);
                if (Array.isArray(parsed)) {
                    details = parsed;
                }
            } catch (_) {
                details = [];
            }
        }
        if (message !== '') {
            Toast.show(message, status, { details, persistent });
        }
    }
}

// Menyaring kolom masukan bernomor (seperti Nomor HP) agar hanya menerima digit 0-9
function initNumericInputs() {
    const inputs = document.querySelectorAll('input[data-numeric-only="true"]');
    inputs.forEach((input) => {
        input.addEventListener('input', () => {
            input.value = input.value.replace(/[^0-9]/g, '');
        });
    });
}

// Menahan pengiriman formulir berkelas .form-confirm-delete hingga pengguna menyetujui di modal
function initDeleteForms() {
    const deleteForms = document.querySelectorAll('form.form-confirm-delete');
    deleteForms.forEach((form) => {
        form.addEventListener('submit', (e) => {
            e.preventDefault();
            const message = form.dataset.confirmMessage || 'Apakah Anda benar-benar ingin menghapus data ini?';
            CustomModal.confirm(message, (isConfirmed) => {
                if (isConfirmed) {
                    form.submit();
                }
            });
        });
    });
}

// Membangun satu baris ringkasan secara aman lewat DOM API (mencegah DOM XSS)
function createSummaryRow(label, value) {
    const p = document.createElement('p');
    const strong = document.createElement('strong');
    strong.textContent = `${label}: `;
    p.appendChild(strong);
    p.appendChild(document.createTextNode(value));
    return p;
}

// Mengelola formulir catat pembayaran: sinkronisasi datalist warga, kalkulator total langsung, dan modal konfirmasi
function initPembayaranForm() {
    const form = document.getElementById('form-pembayaran');
    if (!form) {
        return;
    }

    const wargaInput = document.getElementById('warga_input');
    const idWargaInput = document.getElementById('id_warga');
    const wargaDatalist = document.getElementById('warga-list');
    const jumlahInput = document.getElementById('jumlah_per_bulan');
    const totalDisplay = document.getElementById('total_bayar_display');
    const tglInput = document.getElementById('tgl_bayar');
    const tahunInput = document.getElementById('tahun_iuran');
    const checkboxContainer = document.getElementById('checkbox-bulan');
    const btnSelectAll = document.getElementById('btn-select-all-months');
    const btnClearAll = document.getElementById('btn-clear-all-months');
    const modal = document.getElementById('modal-confirm-submit');
    const modalSummary = document.getElementById('modal-summary');
    const btnCancel = document.getElementById('btn-cancel-submit');
    const btnConfirm = document.getElementById('btn-confirm-submit');
    const summaryWargaText = document.getElementById('summary-warga-text');
    const summaryBulanCount = document.getElementById('summary-bulan-count');
    const summaryNominalText = document.getElementById('summary-nominal-text');

    // Bangun peta cepat label warga -> id warga (O(1) lookup)
    const wargaMap = new Map();
    if (wargaDatalist) {
        Array.from(wargaDatalist.options).forEach((opt) => {
            const label = opt.value.trim();
            const id = opt.dataset.id || '';
            if (label !== '' && id !== '') {
                wargaMap.set(label, id);
            }
        });
    }

    function syncWargaId() {
        const typed = wargaInput.value.trim();
        const matchedId = wargaMap.get(typed) || '';
        idWargaInput.value = matchedId;
        if (typed !== '' && matchedId === '') {
            wargaInput.setCustomValidity('Silakan pilih warga yang valid dari daftar pencarian.');
        } else {
            wargaInput.setCustomValidity('');
        }
        if (summaryWargaText) {
            summaryWargaText.textContent = matchedId !== '' ? typed : 'Belum dipilih';
        }
        return matchedId;
    }

    function updateTotal() {
        const allBoxes = checkboxContainer.querySelectorAll('input[type="checkbox"]');
        let checkedCount = 0;
        allBoxes.forEach((cb) => {
            if (cb.checked) {
                checkedCount++;
            }
            const labelEl = cb.closest('label');
            if (labelEl) {
                labelEl.classList.toggle('is-checked', cb.checked);
            }
        });
        const nominal = Math.max(0, parseInt(jumlahInput.value, 10) || 0);
        const total = checkedCount * nominal;
        totalDisplay.value = 'Rp ' + total.toLocaleString('id-ID');
        if (summaryBulanCount) {
            summaryBulanCount.textContent = `${checkedCount} bulan`;
        }
        if (summaryNominalText) {
            summaryNominalText.textContent = 'Rp ' + nominal.toLocaleString('id-ID');
        }
        return total;
    }

    wargaInput.addEventListener('input', syncWargaId);
    wargaInput.addEventListener('change', syncWargaId);
    form.addEventListener('input', updateTotal);
    form.addEventListener('change', updateTotal);

    if (btnSelectAll) {
        btnSelectAll.addEventListener('click', () => {
            checkboxContainer.querySelectorAll('input[type="checkbox"]').forEach((cb) => {
                cb.checked = true;
            });
            updateTotal();
        });
    }

    if (btnClearAll) {
        btnClearAll.addEventListener('click', () => {
            checkboxContainer.querySelectorAll('input[type="checkbox"]').forEach((cb) => {
                cb.checked = false;
            });
            updateTotal();
        });
    }

    // Sinkronisasi awal saat halaman dimuat
    syncWargaId();
    updateTotal();

    const closeModal = () => modal.classList.remove('active');

    form.addEventListener('submit', (e) => {
        e.preventDefault();
        const matchedId = syncWargaId();

        if (!form.checkValidity()) {
            form.reportValidity();
            return;
        }

        if (!matchedId) {
            Toast.show('Warga harus dipilih dari daftar pencarian yang tersedia.', 'error');
            wargaInput.focus();
            return;
        }

        const checkedBoxes = Array.from(checkboxContainer.querySelectorAll('input[type="checkbox"]:checked'));
        if (checkedBoxes.length === 0) {
            Toast.show('Pilih minimal satu bulan iuran yang akan dibayar.', 'error');
            return;
        }

        const bulanText = checkedBoxes.map((cb) => cb.dataset.nama || cb.value).join(', ');
        const total = updateTotal();

        // Bangun ringkasan modal menggunakan DOM API aman (anti DOM XSS)
        modalSummary.textContent = '';
        modalSummary.appendChild(createSummaryRow('Warga', wargaInput.value.trim()));
        modalSummary.appendChild(createSummaryRow('Tanggal Bayar', tglInput.value));
        modalSummary.appendChild(createSummaryRow('Tahun Iuran', tahunInput.value));
        modalSummary.appendChild(createSummaryRow('Bulan', `${bulanText} (${checkedBoxes.length} bulan)`));
        modalSummary.appendChild(createSummaryRow('Total Pembayaran', 'Rp ' + total.toLocaleString('id-ID')));

        modal.classList.add('active');
    });

    btnCancel.addEventListener('click', closeModal);
    modal.addEventListener('click', (e) => {
        if (e.target === modal) {
            closeModal();
        }
    });
    document.addEventListener('keydown', (e) => {
        if (e.key === 'Escape' && modal.classList.contains('active')) {
            closeModal();
        }
    });

    btnConfirm.addEventListener('click', () => {
        btnConfirm.disabled = true;
        btnConfirm.textContent = 'Menyimpan...';
        form.submit();
    });
}

// Mengelola tombol cetak A4 serta visibilitas filter dinamis (per bulan, per tahun, per warga) pada halaman laporan
function initLaporanForm() {
    const btnPrintNow = document.getElementById('btn-print-now');
    if (btnPrintNow) {
        btnPrintNow.addEventListener('click', () => window.print());
    }

    const form = document.getElementById('form-laporan');
    if (!form) {
        return;
    }

    const jenisSelect = document.getElementById('jenis_laporan');
    const groupBulan = document.getElementById('group-filter-bulan');
    const groupWarga = document.getElementById('group-filter-warga');
    const tahunInput = document.getElementById('filter_tahun');
    const hintTahunWarga = document.getElementById('hint-tahun-warga');
    const wargaInput = document.getElementById('laporan_warga_input');
    const idWargaInput = document.getElementById('laporan_id_warga');
    const wargaDatalist = document.getElementById('laporan-warga-list');

    const wargaMap = new Map();
    if (wargaDatalist) {
        Array.from(wargaDatalist.options).forEach((opt) => {
            const label = opt.value.trim();
            const id = opt.dataset.id || '';
            if (label !== '' && id !== '') {
                wargaMap.set(label, id);
            }
        });
    }

    function syncLaporanWargaId() {
        if (!wargaInput || !idWargaInput) {
            return '';
        }
        const typed = wargaInput.value.trim();
        const matchedId = wargaMap.get(typed) || '';
        idWargaInput.value = matchedId;
        if (jenisSelect.value === 'warga' && typed !== '' && matchedId === '') {
            wargaInput.setCustomValidity('Silakan pilih warga yang valid dari daftar pencarian.');
        } else {
            wargaInput.setCustomValidity('');
        }
        return matchedId;
    }

    function updateFilterVisibility() {
        const jenis = jenisSelect.value;
        const isBulanan = jenis === 'bulanan';
        const isWarga = jenis === 'warga';

        if (groupBulan) {
            groupBulan.hidden = !isBulanan;
        }
        if (groupWarga) {
            groupWarga.hidden = !isWarga;
        }
        if (hintTahunWarga) {
            hintTahunWarga.hidden = !isWarga;
        }
        if (tahunInput) {
            tahunInput.required = !isWarga;
            tahunInput.placeholder = isWarga ? 'Kosongkan untuk semua tahun' : String(new Date().getFullYear());
            if (!isWarga && tahunInput.value.trim() === '') {
                tahunInput.value = String(new Date().getFullYear());
            }
        }
        if (wargaInput) {
            wargaInput.required = isWarga;
            if (!isWarga) {
                wargaInput.setCustomValidity('');
            }
        }
        syncLaporanWargaId();
    }

    jenisSelect.addEventListener('change', updateFilterVisibility);
    if (wargaInput) {
        wargaInput.addEventListener('input', syncLaporanWargaId);
        wargaInput.addEventListener('change', syncLaporanWargaId);
    }

    form.addEventListener('submit', (e) => {
        if (jenisSelect.value === 'warga') {
            const matchedId = syncLaporanWargaId();
            if (!matchedId) {
                e.preventDefault();
                Toast.show('Silakan pilih warga dari daftar pencarian terlebih dahulu.', 'error');
                if (wargaInput) {
                    wargaInput.focus();
                }
            }
        }
    });

    updateFilterVisibility();
}

// Jalankan seluruh inisialisasi antarmuka setelah struktur DOM selesai dimuat
document.addEventListener('DOMContentLoaded', () => {
    initFlashToast();
    initNumericInputs();
    initDeleteForms();
    initPembayaranForm();
    initLaporanForm();
});
