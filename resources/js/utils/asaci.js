/** Classes partagées des écrans ASACI (nouvelle affaire, avenant, suivi). */
export const inputClass =
    'w-full rounded-lg border border-slate-200 bg-white px-3 py-2 text-sm focus:border-slate-400 focus:ring-1 focus:ring-slate-400 focus:outline-none disabled:bg-slate-50 disabled:text-slate-400';
export const primaryButton =
    'inline-flex items-center justify-center min-h-[40px] px-4 py-2 rounded-lg bg-slate-900 text-white text-sm font-medium hover:bg-slate-800 disabled:opacity-50 disabled:cursor-not-allowed';
export const secondaryButton =
    'inline-flex items-center justify-center min-h-[40px] px-4 py-2 rounded-lg border border-slate-200 bg-white text-slate-700 text-sm font-medium hover:bg-slate-50 disabled:opacity-50 disabled:cursor-not-allowed';
export const cardClass = 'rounded-xl border border-slate-200 bg-white p-5 sm:p-6';

export function money(amount) {
    return amount == null ? '—' : `${Number(amount).toLocaleString('fr-FR')} FCFA`;
}

/**
 * Lignes de la prime à afficher, comme sur ASACI : garanties, prime nette (sous-total, troisième élément à true),
 * puis frais et taxes non nuls.
 */
export function quotationLines(quotation) {
    if (!quotation?.guarantees) return [];
    return [
        ...quotation.guarantees.map((item) => [item.label, item.amount]),
        ...(quotation.net != null ? [['Prime nette', quotation.net, true]] : []),
        ['Accessoires', quotation.accessory],
        ['Accessoire courtier', quotation.broker_accessory],
        ['Taxes', quotation.taxes],
        ['FGA', quotation.fga],
        ['Carte brune CEDEAO', quotation.cedeao],
        ['Certificat CIMA', quotation.cima],
    ].filter(([, amount, subtotal]) => subtotal || amount);
}

/**
 * Date d'échéance (AAAA-MM-JJ) d'une période : la veille de la date anniversaire. Si ce jour n'existe pas dans le
 * mois d'arrivée (31 janvier + 1 mois), la période finit le dernier jour de ce mois. Indicative : ASACI la fixe.
 */
export function expiryDate(start, months) {
    if (!start || !months) return '';
    const [y, m, d] = start.split('-').map(Number);
    const lastDay = new Date(y, m - 1 + Number(months) + 1, 0).getDate();
    const end = d > lastDay ? new Date(y, m - 1 + Number(months), lastDay) : new Date(y, m - 1 + Number(months), d - 1);
    return `${end.getFullYear()}-${String(end.getMonth() + 1).padStart(2, '0')}-${String(end.getDate()).padStart(2, '0')}`;
}

/** Date du jour (AAAA-MM-JJ) à l'heure locale. */
export function today() {
    const now = new Date();
    return new Date(now.getTime() - now.getTimezoneOffset() * 60000).toISOString().slice(0, 10);
}

export function requestStatusClass(status) {
    return (
        {
            draft: 'bg-slate-100 text-slate-700',
            quoted: 'bg-sky-50 text-sky-700',
            payment: 'bg-amber-50 text-amber-700',
            issuing: 'bg-amber-50 text-amber-700',
            issued: 'bg-emerald-50 text-emerald-700',
            cancelled: 'bg-slate-100 text-slate-500',
        }[status] ?? 'bg-slate-100 text-slate-700'
    );
}
