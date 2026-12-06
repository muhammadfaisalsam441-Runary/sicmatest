export function assetKey(doc) {
    return Array.from(doc.head.querySelectorAll('script[type="module"][src], link[rel="stylesheet"][href]'))
        .map((node) => node.getAttribute('src') || node.getAttribute('href')).join('|');
}

function isModalElement(node) {
    return Boolean(node && node.nodeType === 1 && node.hasAttribute?.('data-modal-name'));
}

function isDialogOpen(node) {
    if (!node || node.nodeType !== 1) return false;
    return Boolean(node.open || node.hasAttribute?.('open'));
}

function modalName(node) {
    return node.getAttribute?.('data-modal-name') ?? node.dataset?.modalName ?? '';
}

function directBodyDialogs(doc) {
    return Array.from(doc?.body?.children || []).filter((node) => isModalElement(node));
}

export function normalizeSignature(html) {
    return (html || '')
        .replace(/<([a-z0-9-]+)([^>]*\bdata-morph-volatile\b[^>]*)>[\s\S]*?<\/\1>/gi, '<$1$2></$1>')
        .replace(/Data pukul \d{2}[.:]\d{2}(?:\s*WITA)?/g, 'Data pukul')
        .replace(/Sekarang • \d{2}[.:]\d{2}(?:\s*WITA)?/g, 'Sekarang')
        .replace(/Diperbarui\s+\d{2}[.:]\d{2}(?:\s*WITA)?/g, 'Diperbarui');
}

function normalizeDialogHtml(html) {
    return normalizeSignature(html)
        .replace(/\s+data-modal-open="(?:true|false)"/g, '')
        .replace(/\s+x-cloak(?:="[^"]*")?/g, '');
}

export function syncVolatileNodes(currentRoot, nextRoot) {
    if (!currentRoot || !nextRoot) return;
    const currentNodes = Array.from(currentRoot.querySelectorAll?.('[data-morph-volatile]') || []);
    const nextNodes = Array.from(nextRoot.querySelectorAll?.('[data-morph-volatile]') || []);
    if (currentNodes.length === 0 || currentNodes.length !== nextNodes.length) return;
    for (let i = 0; i < currentNodes.length; i++) {
        if (currentNodes[i].tagName !== nextNodes[i].tagName) continue;
        if (currentNodes[i].textContent !== nextNodes[i].textContent) {
            currentNodes[i].textContent = nextNodes[i].textContent;
        }
    }
}

export function pageSignature(doc) {
    const bodyDialogs = directBodyDialogs(doc)
        .map((node) => normalizeDialogHtml(node.outerHTML))
        .join('||');

    return [
        normalizeSignature(doc.querySelector('header')?.innerHTML),
        normalizeSignature(doc.querySelector('main')?.innerHTML),
        bodyDialogs,
    ].join('||');
}

export function syncBodyDialogs(currentDoc, nextDoc, Alpine = globalThis.Alpine, renderIcons = null) {
    if (!currentDoc?.body || !nextDoc?.body) return;

    const currentDialogs = directBodyDialogs(currentDoc);
    const nextDialogs = directBodyDialogs(nextDoc);
    const currentByName = new Map();
    const nextByName = new Map();

    for (const dialog of currentDialogs) {
        const name = modalName(dialog);
        if (name) currentByName.set(name, dialog);
    }

    for (const dialog of nextDialogs) {
        const name = modalName(dialog);
        if (name) nextByName.set(name, dialog);
    }

    for (const currentEl of currentDialogs) {
        const name = modalName(currentEl);
        if (!name || isDialogOpen(currentEl)) continue;

        if (!nextByName.has(name)) {
            Alpine?.destroyTree?.(currentEl);
            currentEl.remove();
            continue;
        }

        const nextEl = nextByName.get(name);
        if (normalizeDialogHtml(currentEl.outerHTML) !== normalizeDialogHtml(nextEl.outerHTML)) {
            const imported = typeof currentDoc.importNode === 'function' ? currentDoc.importNode(nextEl, true) : nextEl;
            Alpine?.destroyTree?.(currentEl);
            currentEl.replaceWith(imported);
            renderIcons?.(imported);
            Alpine?.initTree?.(imported);
        }
    }

    const toastHost = currentDoc.body.querySelector?.('[data-toast-host]') || null;
    for (const nextEl of nextDialogs) {
        const name = modalName(nextEl);
        if (!name || currentByName.has(name)) continue;

        const imported = typeof currentDoc.importNode === 'function' ? currentDoc.importNode(nextEl, true) : nextEl;
        if (toastHost && toastHost.parentNode === currentDoc.body) {
            currentDoc.body.insertBefore(imported, toastHost);
        } else {
            currentDoc.body.appendChild(imported);
        }
        renderIcons?.(imported);
        Alpine?.initTree?.(imported);
    }
}

export function syncAttributes(target, source) {
    for (const attr of Array.from(target.attributes)) {
        if (attr.name !== 'style' && !source.hasAttribute(attr.name)) {
            target.removeAttribute(attr.name);
        }
    }
    for (const attr of Array.from(source.attributes)) {
        if (attr.name === 'x-cloak') continue;
        if (target.getAttribute(attr.name) !== attr.value) {
            target.setAttribute(attr.name, attr.value);
        }
    }
    if (target.tagName === 'INPUT' || target.tagName === 'TEXTAREA') {
        if (target.type === 'checkbox' || target.type === 'radio') target.checked = source.checked;
        else if (target.type !== 'file') target.value = source.value;
    } else if (target.tagName === 'OPTION') {
        target.selected = source.selected;
    }
}

export function morphNode(current, next, silent = false, Alpine = globalThis.Alpine) {
    if (current.nodeType !== next.nodeType) {
        if (current.nodeType === 1) Alpine?.destroyTree(current);
        current.replaceWith(next);
        if (next.nodeType === 1) Alpine?.initTree(next);
        return;
    }
    if (current.nodeType === 3 || current.nodeType === 8) {
        if (current.nodeValue !== next.nodeValue) current.nodeValue = next.nodeValue;
        return;
    }
    if (current.nodeType !== 1) return;

    if (current.tagName !== next.tagName
        || current.id !== next.id
        || (current.dataset?.modalName || '') !== (next.dataset?.modalName || '')) {
        if (silent && isModalElement(current) && isDialogOpen(current)) {
            return;
        }
        Alpine?.destroyTree(current);
        current.replaceWith(next);
        Alpine?.initTree(next);
        return;
    }

    if (current.tagName === 'SVG') {
        if (current.outerHTML !== next.outerHTML) current.replaceWith(next);
        return;
    }

    if (silent && isModalElement(current)) {
        if (isDialogOpen(current)) return;
        if (normalizeDialogHtml(current.outerHTML) === normalizeDialogHtml(next.outerHTML)) {
            return;
        }
        Alpine?.destroyTree(current);
        current.replaceWith(next);
        Alpine?.initTree(next);
        return;
    }

    if (current.hasAttribute('data-ambient-backdrop')
        && current.getAttribute('data-ambient-backdrop') === next.getAttribute('data-ambient-backdrop')) {
        return;
    }

    const hasAlpine = current.hasAttribute('x-data') || next.hasAttribute('x-data');
    if (hasAlpine) {
        if (silent && normalizeSignature(current.outerHTML) === normalizeSignature(next.outerHTML)) {
            syncVolatileNodes(current, next);
            return;
        }
        if (!silent || current.outerHTML !== next.outerHTML) {
            Alpine?.destroyTree(current);
            current.replaceWith(next);
            Alpine?.initTree(next);
        }
        return;
    }

    syncAttributes(current, next);
    morphChildren(current, next, silent, Alpine);
}

export function morphChildren(target, source, silent = false, Alpine = globalThis.Alpine) {
    const currentNodes = Array.from(target.childNodes);
    const nextNodes = Array.from(source.childNodes);
    const common = Math.min(currentNodes.length, nextNodes.length);

    for (let i = 0; i < common; i++) {
        morphNode(currentNodes[i], nextNodes[i], silent, Alpine);
    }
    for (let i = common; i < nextNodes.length; i++) {
        const added = nextNodes[i];
        target.appendChild(added);
        if (added.nodeType === 1) Alpine?.initTree(added);
    }
    for (let i = currentNodes.length - 1; i >= common; i--) {
        const removed = currentNodes[i];
        if (silent && isModalElement(removed) && isDialogOpen(removed)) continue;
        if (removed.nodeType === 1) Alpine?.destroyTree(removed);
        removed.remove();
    }
}
