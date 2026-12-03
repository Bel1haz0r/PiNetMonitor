import { useEffect, useState } from 'react';
import { api } from '../api';
import { dateTime } from '../format';

/** Tokens for the phone app and what a remote client needs to know to connect. */
export default function Access({ t, lang }) {
    const [info, setInfo] = useState(null);
    const [name, setName] = useState('');
    const [fresh, setFresh] = useState(null);
    const [error, setError] = useState(null);

    const load = () => api.get('access').then(setInfo).catch((e) => setError(e.message));
    useEffect(() => { load(); }, []);

    const create = (e) => {
        e.preventDefault();
        setError(null);
        api.post('access/tokens', { name: name.trim() }).then((row) => { setFresh(row); setName(''); load(); }).catch((err) => setError(err.message));
    };
    const revoke = (token) => {
        if (!window.confirm(t('a.revoke_confirm').replace(':name', token.name))) return;
        api.del('access/tokens/' + token.id).then(() => { if (fresh?.id === token.id) setFresh(null); load(); }).catch((err) => setError(err.message));
    };

    if (!info) return <div className="card muted text-sm">{error ?? '…'}</div>;

    return (
        <div className="card space-y-3">
            <h2 className="font-semibold">{t('a.title')}</h2>
            <p className="max-w-3xl text-sm">{t('a.intro')}</p>
            <dl className="grid gap-x-6 gap-y-1 text-sm sm:grid-cols-[max-content_1fr]">
                <dt className="muted">{t('a.home')}</dt>
                <dd className="font-mono text-xs break-all">http://{window.location.hostname}:{info.http_port}</dd>
                <dt className="muted">{t('a.remote')}</dt>
                <dd className="font-mono text-xs break-all">https://&lt;{t('a.external_ip')}&gt;:{info.https_port}</dd>
                <dt className="muted">{t('a.fingerprint')}</dt>
                <dd className="font-mono text-xs break-all">{info.tls_fingerprint ?? <span className="text-bad font-sans">{t('a.no_cert')}</span>}</dd>
                <dt className="muted">{t('a.instance')}</dt>
                <dd className="font-mono text-xs break-all">{info.instance_id}</dd>
            </dl>
            <p className="muted max-w-3xl text-xs">{t('a.forward_hint').replace(':port', info.https_port).replace(':http', info.http_port)}</p>

            {info.tokens.length > 0 && (
                <div className="overflow-x-auto">
                    <table className="tbl w-full min-w-[480px]">
                        <thead><tr><th>{t('a.name')}</th><th>{t('a.starts')}</th><th>{t('a.created')}</th><th>{t('a.last_used')}</th><th /></tr></thead>
                        <tbody>
                            {info.tokens.map((k) => (
                                <tr key={k.id}>
                                    <td>{k.name}</td>
                                    <td className="font-mono text-xs">{k.hint}…</td>
                                    <td className="whitespace-nowrap tabular-nums">{dateTime(k.created_at, lang)}</td>
                                    <td className="whitespace-nowrap tabular-nums">{k.last_used_at ? dateTime(k.last_used_at, lang) : t('a.never')}</td>
                                    <td className="text-right"><button type="button" className="btn" onClick={() => revoke(k)}>{t('a.revoke')}</button></td>
                                </tr>
                            ))}
                        </tbody>
                    </table>
                </div>
            )}

            {fresh && (
                <div className="rounded border border-slate-300 p-3 dark:border-slate-700">
                    <div className="text-sm font-medium">{t('a.new_token').replace(':name', fresh.name)}</div>
                    <div className="mt-1 font-mono text-sm break-all select-all">{fresh.token}</div>
                    <div className="muted mt-1 text-xs">{t('a.shown_once')}</div>
                </div>
            )}

            <form onSubmit={create} className="flex flex-wrap items-end gap-3">
                <div>
                    <label className="label" htmlFor="token_name">{t('a.new_name')}</label>
                    <input id="token_name" value={name} maxLength={60} onChange={(e) => setName(e.target.value)} placeholder={t('a.name_placeholder')} />
                </div>
                <button className="btn btn-primary" type="submit" disabled={!name.trim()}>{t('a.create')}</button>
                {error && <span className="text-sm text-bad">{error}</span>}
            </form>
        </div>
    );
}
