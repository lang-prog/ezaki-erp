import { Link, usePage } from '@inertiajs/react';
import { useState } from 'react';
import CompanyLayout from '../../Layouts/CompanyLayout';
import PartyMoneyModal from '../../Components/PartyMoneyModal';
import { translate } from '../../i18n';
import { useCoreApi } from '../../useCoreApi';

export default function PartyProfile({ party, kind, cashboxes = [], banks = [], capabilities = {}, canPost = false }) {
    const { locale } = usePage().props;
    const t = (key) => translate(locale, key);
    const [moneyModal, setMoneyModal] = useState(false);
    const { notice, processing, send } = useCoreApi();
    const customer = kind === 'customer';
    const archive = async () => {
        if (!window.confirm(t('archivePartyConfirm').replace(':name', party.name))) return;
        const reason = window.prompt(t('partyArchiveReason'));
        if (reason !== null) await send(`parties/${party.id}/archive`, 'POST', { reason });
    };
    const restore = async () => {
        if (!window.confirm(t('restorePartyConfirm').replace(':name', party.name))) return;
        const reason = window.prompt(t('partyRestoreReason'));
        if (reason !== null) await send(`parties/${party.id}/restore`, 'POST', { reason });
    };

    return <CompanyLayout title={party.name}>
        <Link href={customer ? '/customers' : '/suppliers'} className="text-sm underline">{customer ? t('customers') : t('suppliers')}</Link>
        <div className="erp-page-header"><div><p className="eyebrow">{customer ? t('customer') : t('supplier')}</p><h1>{party.name}</h1><p>{party.account?.code ?? '—'} · {t('accountStatement')}</p></div><div className="row-actions"><span className={`party-kind party-kind--${party.status === 'archived' ? 'archived' : customer ? 'customer' : 'supplier'}`}>{party.status === 'archived' ? t('partyArchived') : customer ? t('isCustomer') : t('isSupplier')}</span>{party.status === 'active' && capabilities['parties.archive'] && <button type="button" className="secondary-button" disabled={processing} onClick={archive}>{t('archive')}</button>}{party.status === 'archived' && capabilities['parties.restore'] && <button type="button" className="primary-button" disabled={processing} onClick={restore}>{t('restore')}</button>}</div></div>
        <section className="party-profile-card"><div className="party-profile-facts"><div><span>{t('accountCode')}</span><strong>{party.account?.code ?? '—'}</strong></div><div><span>{t('email')}</span><strong>{party.email ?? '—'}</strong></div><div><span>{t('phone')}</span><strong>{party.phone ?? '—'}</strong></div><div><span>{t('address')}</span><strong>{party.address ?? '—'}</strong></div></div><div className="row-actions">{capabilities['accounting.view'] && <Link className="erp-button erp-button--secondary" href={`/reports/account-statement?account_id=${party.account_id}`}>{t('accountStatement')}</Link>}{canPost && <button type="button" className={`erp-button ${customer ? 'erp-button--primary' : 'erp-button--danger'}`} onClick={() => setMoneyModal(true)}>{customer ? t('postReceipt') : t('postVoucher')}</button>}</div></section>
        {moneyModal && <PartyMoneyModal party={party} kind={kind} cashboxes={cashboxes} banks={banks} locale={locale} onClose={() => setMoneyModal(false)} />}
        {notice.message && <p role="status" className={`notice-card ${notice.type}`}>{notice.message}</p>}
    </CompanyLayout>;
}
