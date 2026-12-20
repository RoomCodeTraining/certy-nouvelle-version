import { computed, reactive } from 'vue';
import { usePage } from '@inertiajs/vue3';

/**
 * Entrées du menu latéral selon les droits de l'utilisateur, et l'élément actif d'après l'URL.
 * Les groupes (Production, Finances, Digital, Paramètres) se déplient ; celui de la page courante est ouvert.
 */
export function useNavigation() {
    const page = usePage();
    const user = computed(() => page.props.auth?.user ?? {});
    const isRoot = computed(() => !!user.value.is_root);
    const certyIa = computed(() => page.props.certy_ia ?? null);

    const path = () => page.url.split('?')[0];
    const query = () => new URLSearchParams(page.url.includes('?') ? page.url.split('?')[1] : '');
    const startsWith = (href) => path() === href || path().startsWith(`${href}/`);

    const mainItems = computed(() => [
        { href: '/dashboard', label: 'Tableau de bord', icon: 'home', exact: true },
        { href: '/clients', label: 'Clients', icon: 'users' },
        { href: '/vehicles', label: 'Véhicules', icon: 'car' },
        ...(isRoot.value ? [{ href: '/bordereaux', label: 'Bordereaux', icon: 'files' }] : []),
        ...(user.value.can_view_production
            ? [{ href: '/reports/production', label: 'Rapport de production', icon: 'bars' }]
            : []),
        ...(certyIa.value?.enabled ? [{ href: '/certy-ia', label: certyIa.value.name || 'Certy IA', icon: 'chat' }] : []),
    ]);

    /** Production : la liste des contrats est filtrée par deal_scope ; « Tous » est actif sans filtre. */
    const contractScope = (scope) => () => path() === '/contracts' && (query().get('deal_scope') || null) === scope;

    const groups = computed(() =>
        [
            {
                key: 'production',
                label: 'Production',
                items: [
                    { href: '/asaci-requests', label: 'Demandes en cours', icon: 'clock' },
                    { href: '/contracts', label: 'Tous les contrats', icon: 'file', active: contractScope(null) },
                    { href: '/contracts?deal_scope=new', label: 'Nouvelles affaires', icon: 'filePlus', active: contractScope('new') },
                    { href: '/contracts?deal_scope=endorsement', label: 'Avenants', icon: 'pen', active: contractScope('endorsement') },
                    { href: '/contracts?deal_scope=renewal', label: 'Renouvellements', icon: 'refresh', active: contractScope('renewal') },
                ],
                // Une fiche contrat (/contracts/12) ou le formulaire laissent le groupe ouvert.
                extraActive: () => startsWith('/contracts'),
            },
            {
                key: 'finance',
                label: 'Finances',
                items: [
                    { href: '/encaissements', label: 'Encaissements', icon: 'card' },
                    // Les commissions ASACI et le portefeuille sont ceux du cabinet : réservés à l'administrateur principal,
                    // qui fixe les taux de rétrocession. Les autres voient leur part (celle du bureau pour l'administrateur représentation).
                    ...(isRoot.value
                        ? [
                              { href: '/commissions', label: 'Mes commissions', icon: 'percent', exact: true },
                              { href: '/commissions/taux', label: 'Taux de rétrocession', icon: 'users' },
                              { href: '/commissions/retraits', label: 'Retrait de commissions', icon: 'withdraw' },
                          ]
                        : [{ href: '/commissions/part', label: user.value.is_office_admin ? 'Commissions du bureau' : 'Ma part des commissions', icon: 'percent' }]),
                ],
            },
            {
                key: 'digital',
                label: 'Digital',
                items: [
                    {
                        href: '/digital/attestations',
                        label: 'Attestations',
                        icon: 'shieldCheck',
                        active: () => startsWith('/digital/attestations'),
                    },
                    { href: '/digital/attestations-externes', label: 'Reporting', icon: 'external' },
                    ...(isRoot.value
                        ? [
                              { href: '/digital/bureaux', label: 'Bureaux', icon: 'building' },
                              { href: '/digital/rattachements', label: 'Rattachements', icon: 'link' },
                              { href: '/digital/stock', label: 'Stock', icon: 'box' },
                          ]
                        : []),
                    ...(user.value.can_manage_utilisateurs
                        ? [{ href: '/digital/utilisateurs', label: 'Utilisateurs', icon: 'users' }]
                        : []),
                ],
            },
            ...(user.value.can_manage_asaci_connection
                ? [
                      {
                          key: 'settings',
                          label: 'Paramètres',
                          items: [
                              ...(isRoot.value ? [{ href: '/settings/profile', label: 'Profil', icon: 'user' }] : []),
                              { href: '/settings/asaci', label: 'Connexion ASACI', icon: 'plug' },
                              ...(isRoot.value
                                  ? [{ href: '/settings/report-period', label: 'Export production', icon: 'download' }]
                                  : []),
                              ...(certyIa.value?.enabled && isRoot.value
                                  ? [{ href: '/settings/certy-ia', label: certyIa.value.name || 'Certy IA', icon: 'chat' }]
                                  : []),
                          ],
                      },
                  ]
                : []),
        ].filter((group) => group.items.length),
    );

    function isItemActive(item) {
        if (item.active) return item.active();
        if (item.exact) return path() === item.href;
        // « Attestations » ne doit pas s'allumer sur « Reporting » (attestations-externes).
        if (item.href === '/digital/attestations') return startsWith(item.href);
        return startsWith(item.href);
    }

    function isGroupActive(group) {
        return group.items.some(isItemActive) || !!group.extraActive?.();
    }

    // Production reste ouvert : c'est le cœur du métier. Les autres groupes s'ouvrent sur leurs pages.
    const open = reactive({ production: true, finance: false, digital: isRoot.value, settings: false });
    groups.value.forEach((group) => {
        if (isGroupActive(group)) open[group.key] = true;
    });

    return { mainItems, groups, open, isItemActive, isGroupActive };
}
