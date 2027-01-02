import './bootstrap';
/**
 * Datari lightweight frontend enhancements.
 * Intentionally dependency-free for fast loads over Ghanaian 3G/4G networks.
 */

window.datariCopy = async function datariCopy(text, trigger) {
    if (!text) return false;

    try {
        if (navigator.clipboard && window.isSecureContext) {
            await navigator.clipboard.writeText(text);
        } else {
            const area = document.createElement('textarea');
            area.value = text;
            area.setAttribute('readonly', '');
            area.style.position = 'fixed';
            area.style.opacity = '0';
            document.body.appendChild(area);
            area.select();
            document.execCommand('copy');
            document.body.removeChild(area);
        }

        if (trigger) {
            const original = trigger.dataset.label || trigger.textContent.trim();
            trigger.dataset.label = original;
            trigger.textContent = trigger.dataset.copiedLabel || 'Copied';
            trigger.setAttribute('data-copied', 'true');
            window.setTimeout(() => {
                trigger.textContent = original;
                trigger.removeAttribute('data-copied');
            }, 1800);
        }

        return true;
    } catch {
        return false;
    }
};

window.datariFormatGhanaPhone = function datariFormatGhanaPhone(value) {
    const raw = String(value || '').replace(/\D+/g, '');
    if (!raw) return '';

    if (raw.startsWith('233') && raw.length <= 12) {
        const local = '0' + raw.slice(3);
        return [local.slice(0, 3), local.slice(3, 6), local.slice(6, 10)].filter(Boolean).join(' ');
    }

    if (raw.startsWith('0') && raw.length <= 10) {
        return [raw.slice(0, 3), raw.slice(3, 6), raw.slice(6, 10)].filter(Boolean).join(' ');
    }

    return String(value || '');
};
