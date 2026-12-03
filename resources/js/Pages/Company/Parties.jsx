import { Link, router, useForm, usePage } from '@inertiajs/react';
import { useState } from 'react';
import CompanyLayout from '../../Layouts/CompanyLayout';
import { translate } from '../../i18n';
import { useCoreApi } from '../../useCoreApi';

export default function Parties({ parties, reportRows, reportSummary = {}, kind = null, from = '', to = '', search = '', statusFilter = 'active', accounts = [], capabilities = {} }) {
    const { locale, flash = {}, errors = {} } = usePage().props;
    const t = (key) => translate(locale, key);
    const { notice, processing, send } = useCoreApi();
    const importForm = useForm({ file: null, customer_parent_account_id: '', supplier_parent_account_id: '' });
    const rows = reportRows?.data ?? parties?.data ?? [];
    const [editing, setEditing] = useState(null);
    const [showCreate, setShowCreate] = useState(false);
    const [filters, setFilters] = useState({ q: search, status: statusFilter, from, to });
    const [form, setForm] = useState({ name: '', parent_account_id: '', email: '', phone: '', tax_number: '', address: '', is_customer: kind !== 'supplier', is_supplier: kind === 'supplier', opening_balance: '0', credit_limit: '' });
    const number = (value, fraction = 2) => new Intl.NumberFormat(locale === 'ar' ? 'ar-EG' : 'en-US', { minimumFractionDigits: fraction, maximumFractionDigits: fraction }).format(Number(value ?? 0));
    const paginationLabel = (label) => label.replace(/<[^>]*>/g, '').replace(/&laquo;/g, '«').replace(/&raquo;/g, '»').replace(/&hellip;/g, '…');
    const partyTitle = kind === 'customer' ? t('customers') : kind === 'supplier' ? t('suppliers') : t('parties');
    const reportTitle = kind === 'customer' ? t('customerBalances') : kind === 'supplier' ? t('supplierBalances') : t('partyBalances');
    const update = (key, value) => setForm((current) => ({ ...current, [key]: value }));
    const openEdit = (party) => setEditing({ id: party.id, name: party.name, parent_account_id: party.parent_account_id ?? party.account_id ?? '', email: party.email ?? '', phone: party.phone ?? '', tax_number: party.tax_number ?? '', address: party.address ?? '', is_customer: Boolean(party.is_customer), is_supplier: Boolean(party.is_supplier), opening_balance: party.opening_balance ?? '0', credit_limit: party.credit_limit ?? '' });
    const applyFilters = (event) => {
        event.preventDefault();
        router.get(window.location.pathname, filters, { preserveState: true, preserveScroll: true, replace: true });
    };
    const clearSearch = () => {
        const next = { ...filters, q: '' };
        setFilters(next);
        router.get(window.location.pathname, next, { preserveState: true, preserveScroll: true, replace: true });
    };
    const archiveParty = async (party) => {
        if (!window.confirm(t('archivePartyConfirm').replace(':name', party.name))) return;
        const reason = window.prompt(t('partyArchiveReason'));
        if (reason === null) return;
        await send(`parties/${party.id}/archive`, 'POST', { reason });
    };
    const restoreParty = async (party) => {
        if (!window.confirm(t('restorePartyConfirm').replace(':name', party.name))) return;
        const reason = window.prompt(t('partyRestoreReason'));
        if (reason === null) return;
        await send(`parties/${party.id}/restore`, 'POST', { reason });
    };
    const sample = JSON.stringify({ schema_version: 1, cutoff_date: '2026-09-30', parties: [{ name: 'عميل تجريبي', type: 'customer', opening_balance: 12500, opening_balance_direction: 'debit', phone: '', email: '' }, { name: 'مورد تجريبي', type: 'supplier', opening_balance: 8300, opening_balance_direction: 'credit', phone: '', email: '' }] }, null, 2);

    return <CompanyLayout title={partyTitle}>
        <div className="erp-page-header parties-header">
            <div><p className="eyebrow">{t('reports')} · {partyTitle}</p><h1>{reportTitle}</h1><p>{t('partyReportIntro')}</p></div>
            <div className="erp-toolbar no-print"><button type="button" className="secondary-button" onClick={() => window.print()}>{t('printReport')}</button>{capabilities['parties.create'] && <button type="button" className="primary-button" onClick={() => setShowCreate((current) => !current)}>{showCreate ? t('close') : t('createParty')}</button>}</div>
        </div>

        {kind === null && capabilities['parties.create'] && <section className="erp-section no-print"><div className="erp-section__header"><div><h2>{t('simplePartyImportTitle')}</h2><p>{t('simplePartyImportHint')}</p></div><a className="secondary-button" download="party-opening-balances-template.json" href={`data:application/json;charset=utf-8,${encodeURIComponent(sample)}`}>{t('downloadImportTemplate')}</a></div><form onSubmit={(event) => { event.preventDefault(); importForm.post('/parties/import', { forceFormData: true, preserveScroll: true, onSuccess: () => importForm.reset() }); }} className="party-form"><label className="field"><span>{t('importJsonFile')}</span><input required type="file" accept=".json,application/json,text/plain" onChange={(event) => importForm.setData('file', event.target.files?.[0] ?? null)} /></label><label className="field"><span>{t('customerImportParent')}</span><select value={importForm.data.customer_parent_account_id} onChange={(event) => importForm.setData('customer_parent_account_id', event.target.value)}><option value="">{t('useDefaultCustomerParent')}</option>{accounts.filter((account) => account.account_type === 'asset').map((account) => <option key={account.id} value={account.id}>{account.code} · {account.name}</option>)}</select></label><label className="field"><span>{t('supplierImportParent')}</span><select value={importForm.data.supplier_parent_account_id} onChange={(event) => importForm.setData('supplier_parent_account_id', event.target.value)}><option value="">{t('useDefaultSupplierParent')}</option>{accounts.filter((account) => account.account_type === 'liability').map((account) => <option key={account.id} value={account.id}>{account.code} · {account.name}</option>)}</select></label><div className="field"><span>{t('importCutoffRule')}</span><p className="permission-note">{t('importCutoffRuleDetails')}</p></div><button type="submit" disabled={importForm.processing} className="primary-button">{importForm.processing ? t('importWorking') : t('importNow')}</button></form>{errors.file && <p role="alert" className="notice-card error">{errors.file}</p>}{errors.customer_parent_account_id && <p role="alert" className="notice-card error">{errors.customer_parent_account_id}</p>}{errors.supplier_parent_account_id && <p role="alert" className="notice-card error">{errors.supplier_parent_account_id}</p>}{flash.simplePartyImport && <div role="status" className="notice-card success"><strong>{t('importCompleted')}</strong><p>{t('importSummary')}: {flash.simplePartyImport.created} {t('importCreated')}, {flash.simplePartyImport.skipped} {t('importSkipped')}, {flash.simplePartyImport.reparented ?? 0} {t('importReparented')}.</p><small>{t('importEffectiveDate')}: {flash.simplePartyImport.effective_date}</small>{flash.simplePartyImport.skipped_names?.length > 0 && <p>{t('importSkippedNames')}: {flash.simplePartyImport.skipped_names.join('، ')}</p>}</div>}</section>}

        <section className="erp-section party-report-section printable-report">
            <div className="erp-section__header party-report-heading"><div><h2>{reportTitle}</h2><p>{t('partyReportPeriod')}: <strong>{from}</strong> — <strong>{to}</strong></p></div><span className="report-count">{number(reportRows?.total ?? rows.length, 0)} {t('partyCount')}</span></div>
            <form onSubmit={applyFilters} className="party-report-filters no-print">
                <label className="field"><span>{kind === 'customer' ? t('searchCustomer') : kind === 'supplier' ? t('searchSupplier') : t('searchCustomerOrSupplier')}</span><input type="search" dir="auto" value={filters.q} onChange={(event) => setFilters({ ...filters, q: event.target.value })} /></label>
                <label className="field"><span>{t('filterStatus')}</span><select value={filters.status} onChange={(event) => setFilters({ ...filters, status: event.target.value })}><option value="active">{t('statusActive')}</option><option value="archived">{t('statusArchived')}</option><option value="all">{t('statusAll')}</option></select></label>
                <label className="field"><span>{t('fromDate')}</span><input type="date" value={filters.from} onChange={(event) => setFilters({ ...filters, from: event.target.value })} required /></label>
                <label className="field"><span>{t('toDate')}</span><input type="date" value={filters.to} onChange={(event) => setFilters({ ...filters, to: event.target.value })} required /></label>
                <div className="row-actions"><button type="submit" className="erp-button erp-button--primary">{t('searchParty')}</button><button type="button" className="erp-button erp-button--secondary" onClick={clearSearch}>{t('clearSearch')}</button></div>
            </form>
            <div className="erp-grid-cards party-summary-cards">
                <div className="erp-card"><span>{t('totalWeight')}</span><strong>{number(reportSummary.weight, 3)}</strong><small>{t('tonUnit')}</small></div>
                <div className="erp-card"><span>{t('goodsValue')}</span><strong>{number(reportSummary.goods_value)}</strong><small>{t('currency')}</small></div>
                <div className="erp-card"><span>{t('periodPayments')}</span><strong>{number(reportSummary.payments)}</strong><small>{t('currency')}</small></div>
                <div className="erp-card erp-card--balance"><span>{t('totalBalance')}</span><strong>{number(reportSummary.balance)}</strong><small>{t('currency')}</small></div>
            </div>
            <div className="erp-table-wrap party-report-table-wrap">
                <table className="erp-table party-report-table">
                    <thead><tr><th>{t('customerSupplier')}</th><th>{t('partyType')}</th><th>{t('status')}</th><th>{t('linkedAccount')}</th><th>{t('weight')}</th><th>{t('goodsValue')}</th><th>{t('invoiceTotal')}</th><th>{t('periodPayments')}</th><th>{t('balance')}</th><th className="no-print">{t('actions')}</th></tr></thead>
                    <tbody>{rows.map((party) => <tr key={party.id}>
                        <td><Link href={`/${party.is_supplier && !party.is_customer ? 'suppliers' : 'customers'}/${party.id}`} className="party-name-link"><strong>{party.name}</strong></Link></td>
                        <td><span className={`party-kind party-kind--${party.party_kind}`}>{party.party_kind === 'both' ? t('customerAndSupplier') : party.party_kind === 'supplier' ? t('isSupplier') : t('isCustomer')}</span></td>
                        <td><span className={`party-kind party-kind--${party.status}`}>{party.status === 'archived' ? t('partyArchived') : t('partyRestored')}</span></td>
                        <td>{party.account?.code ?? '—'}</td>
                        <td>{number(party.weight, 3)}</td><td>{number(party.goods_value)}</td><td>{number(party.invoice_total)}</td><td>{number(party.payments)}</td>
                        <td><strong className={`balance-value ${Number(party.balance) < 0 ? 'is-credit' : 'is-due'}`}>{number(party.balance)}</strong><small className="balance-caption">{Number(party.balance) < 0 ? t('creditBalance') : t('dueBalance')}</small></td>
                        <td className="no-print"><div className="row-actions">
                            <Link href={`/reports/account-statement?account_id=${party.account_id}`} className="table-action">{t('accountStatement')}</Link>
                            {party.status === 'active' && capabilities['parties.update'] && <button type="button" className="table-action" onClick={() => openEdit(party)}>{t('edit')}</button>}
                            {party.status === 'active' && capabilities['parties.archive'] && <button type="button" className="table-action" disabled={processing} onClick={() => archiveParty(party)}>{t('archive')}</button>}
                            {party.status === 'archived' && capabilities['parties.restore'] && <button type="button" className="table-action" disabled={processing} onClick={() => restoreParty(party)}>{t('restore')}</button>}
                        </div></td>
                    </tr>)}</tbody>
                </table>
                {rows.length === 0 && <div className="erp-empty erp-empty--compact"><strong>{t('noRecords')}</strong><span>{search ? t('noPartySearchResults') : t('partyReportEmpty')}</span></div>}
            </div>
            {reportRows?.links && <nav className="pagination no-print" aria-label={t('pagination')}>{reportRows.links.map((link, index) => link.url ? <Link key={`${link.label}-${index}`} href={link.url} className={`erp-button ${link.active ? 'erp-button--primary' : 'erp-button--secondary'}`}>{paginationLabel(link.label)}</Link> : <span key={`${link.label}-${index}`} className="erp-button erp-button--secondary is-disabled">{paginationLabel(link.label)}</span>)}</nav>}
        </section>

        {showCreate && capabilities['parties.create'] && <section className="erp-section party-form-section no-print"><div className="erp-section__header"><div><h2>{t('createParty')}</h2><p>{t('partyFormHint')}</p></div></div><form onSubmit={(event) => { event.preventDefault(); send('parties', 'POST', form); }} className="party-form"><label className="field"><span>{t('customerSupplier')}</span><input required value={form.name} onChange={(event) => update('name', event.target.value)} /></label><label className="field"><span>{t('parentAccount')}</span><select required value={form.parent_account_id} onChange={(event) => update('parent_account_id', event.target.value)}><option value="">{t('parentAccount')}</option>{accounts.map((account) => <option key={account.id} value={account.id}>{account.code} · {account.name}</option>)}</select></label><label className="field"><span>{t('email')}</span><input type="email" value={form.email} onChange={(event) => update('email', event.target.value)} /></label><label className="field"><span>{t('phone')}</span><input value={form.phone} onChange={(event) => update('phone', event.target.value)} /></label><label className="field"><span>{t('taxNumber')}</span><input value={form.tax_number} onChange={(event) => update('tax_number', event.target.value)} /></label><label className="field"><span>{t('openingAmount')}</span><input type="number" step="0.01" value={form.opening_balance} onChange={(event) => update('opening_balance', event.target.value)} /></label><label className="check-control"><input type="checkbox" checked={form.is_customer} onChange={(event) => update('is_customer', event.target.checked)} />{t('isCustomer')}</label><label className="check-control"><input type="checkbox" checked={form.is_supplier} onChange={(event) => update('is_supplier', event.target.checked)} />{t('isSupplier')}</label><button disabled={processing} className="primary-button">{t('createParty')}</button></form></section>}

        {editing && <div className="modal-backdrop no-print"><form onSubmit={(event) => { event.preventDefault(); send(`parties/${editing.id}`, 'PUT', editing); }} className="modal party-edit-modal"><div className="modal-header"><div><p className="eyebrow">{t('edit')}</p><h2>{editing.name}</h2></div><button type="button" className="modal-close" onClick={() => setEditing(null)} aria-label={t('close')}>×</button></div><div className="party-form"><label className="field"><span>{t('customerSupplier')}</span><input required value={editing.name} onChange={(event) => setEditing({ ...editing, name: event.target.value })} /></label><label className="field"><span>{t('parentAccount')}</span><select required value={editing.parent_account_id} onChange={(event) => setEditing({ ...editing, parent_account_id: event.target.value })}>{accounts.map((account) => <option key={account.id} value={account.id}>{account.code} · {account.name}</option>)}</select></label><label className="field"><span>{t('email')}</span><input type="email" value={editing.email} onChange={(event) => setEditing({ ...editing, email: event.target.value })} /></label><label className="field"><span>{t('phone')}</span><input value={editing.phone} onChange={(event) => setEditing({ ...editing, phone: event.target.value })} /></label><label className="field"><span>{t('taxNumber')}</span><input value={editing.tax_number} onChange={(event) => setEditing({ ...editing, tax_number: event.target.value })} /></label><label className="field"><span>{t('openingAmount')}</span><input type="number" step="0.01" value={editing.opening_balance} onChange={(event) => setEditing({ ...editing, opening_balance: event.target.value })} /></label><label className="check-control"><input type="checkbox" checked={editing.is_customer} onChange={(event) => setEditing({ ...editing, is_customer: event.target.checked })} />{t('isCustomer')}</label><label className="check-control"><input type="checkbox" checked={editing.is_supplier} onChange={(event) => setEditing({ ...editing, is_supplier: event.target.checked })} />{t('isSupplier')}</label></div><div className="modal-actions"><button className="primary-button">{t('saveChanges')}</button><button type="button" className="secondary-button" onClick={() => setEditing(null)}>{t('cancel')}</button></div></form></div>}
        {notice.message && <p role="status" className={`notice-card ${notice.type}`}>{notice.message}</p>}
    </CompanyLayout>;
}
