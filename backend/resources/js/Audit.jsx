import React, { useEffect, useState } from "react";
import { api, date } from "./api";
import { Field } from "./Forms";
export function Pagination({ data, onPage, disabled = false }) {
    if (!data) return null;
    return (
        <nav className="pagination" aria-label="Pagination">
            <span>
                {data.total} résultat(s) · Page {data.current_page} sur{" "}
                {data.last_page}
            </span>
            <button
                className="button secondary"
                disabled={disabled || data.current_page <= 1}
                onClick={() => onPage(data.current_page - 1)}
            >
                Précédent
            </button>
            <button
                className="button secondary"
                disabled={disabled || data.current_page >= data.last_page}
                onClick={() => onPage(data.current_page + 1)}
            >
                Suivant
            </button>
        </nav>
    );
}
export function AuditPanel() {
    const [query, setQuery] = useState({ q: "", from: "", to: "" }),
        [page, setPage] = useState(1),
        [result, setResult] = useState(null),
        [error, setError] = useState(""),
        [busy, setBusy] = useState(false);
    useEffect(() => {
        let active = true;
        setBusy(true);
        const timer = setTimeout(() => {
            const params = new URLSearchParams({
                page,
                per_page: 25,
                ...Object.fromEntries(
                    Object.entries(query).filter(([, v]) => v),
                ),
            });
            api(`/audit?${params}`)
                .then((d) => {
                    if (active) {
                        setResult(d);
                        setError("");
                    }
                })
                .catch((e) => {
                    if (active) setError(e.message);
                })
                .finally(() => {
                    if (active) setBusy(false);
                });
        }, 250);
        return () => {
            active = false;
            clearTimeout(timer);
        };
    }, [page, query]);
    return (
        <section className="panel">
            <div className="module-toolbar">
                {[
                    ["q", "Rechercher une action ou un collaborateur", "text"],
                    ["from", "Du", "date"],
                    ["to", "Au", "date"],
                ].map(([key, label, type]) => (
                    <Field
                        key={key}
                        label={label}
                        type={type}
                        value={query[key]}
                        onChange={(e) => {
                            setQuery({ ...query, [key]: e.target.value });
                            setPage(1);
                        }}
                    />
                ))}
            </div>
            {error && (
                <p className="error-box" role="alert">
                    {error}
                </p>
            )}
            <div className="table-scroll" aria-busy={busy}>
                <table>
                    <thead>
                        <tr>
                            <th>Action</th>
                            <th>Collaborateur</th>
                            <th>Objet</th>
                            <th>Date</th>
                        </tr>
                    </thead>
                    <tbody>
                        {result?.data.map((a) => (
                            <tr key={a.id}>
                                <td>{a.action}</td>
                                <td>{a.actor || "—"}</td>
                                <td>
                                    {a.entity_type} #{a.entity_id}
                                </td>
                                <td>{date(a.created_at)}</td>
                            </tr>
                        ))}
                    </tbody>
                </table>
                {result?.total === 0 && (
                    <p className="empty">Aucune action pour ces critères.</p>
                )}
            </div>
            <Pagination data={result} onPage={setPage} disabled={busy} />
        </section>
    );
}
