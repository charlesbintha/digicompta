import React, { useEffect, useState } from "react";
import { api, date } from "./api";
import { Field } from "./Forms";

export function Invitations({ roles, permissions }) {
    const [rows, setRows] = useState([]),
        [form, setForm] = useState({ name: "", email: "", role: "viewer" }),
        [link, setLink] = useState(""),
        [error, setError] = useState(""),
        [busy, setBusy] = useState(false);
    const load = () => api("/invitations").then((d) => setRows(d.invitations));
    useEffect(() => {
        load().catch((e) => setError(e.message));
    }, []);
    async function submit(e) {
        e.preventDefault();
        setBusy(true);
        setError("");
        setLink("");
        try {
            const d = await api("/invitations", { method: "POST", body: form });
            setLink(d.url);
            await load();
        } catch (e) {
            setError(e.message);
        } finally {
            setBusy(false);
        }
    }
    async function revoke(id) {
        setBusy(true);
        setError("");
        try {
            await api(`/invitations/${id}`, { method: "DELETE" });
            await load();
        } catch (e) {
            setError(e.message);
        } finally {
            setBusy(false);
        }
    }
    return (
        <section className="panel settings-card">
            <h2>Inviter par lien</h2>
            <p>
                Le collaborateur choisit lui-même son mot de passe.
                Transmettez-lui le lien en privé : il expire après 72 heures.
                Aucun email n’est envoyé.
            </p>
            <form onSubmit={submit}>
                <div className="form-grid">
                    <Field
                        label="Nom"
                        required
                        value={form.name}
                        onChange={(e) =>
                            setForm({ ...form, name: e.target.value })
                        }
                    />
                    <Field
                        label="Email du nouveau compte"
                        type="email"
                        required
                        value={form.email}
                        onChange={(e) =>
                            setForm({ ...form, email: e.target.value })
                        }
                    />
                    <label className="field">
                        <span>Rôle</span>
                        <select
                            value={form.role}
                            onChange={(e) =>
                                setForm({ ...form, role: e.target.value })
                            }
                        >
                            {roles
                                .filter(
                                    (r) =>
                                        r.key !== "owner" &&
                                        r.permissions.every((p) =>
                                            permissions.includes(p),
                                        ),
                                )
                                .map((r) => (
                                    <option key={r.key} value={r.key}>
                                        {r.name}
                                    </option>
                                ))}
                        </select>
                    </label>
                </div>
                <button className="button primary" disabled={busy}>
                    Créer un lien d’invitation
                </button>
            </form>
            {error && (
                <p className="error-box" role="alert">
                    {error}
                </p>
            )}
            {link && <p className="security-secret">{link}</p>}
            <div className="table-scroll">
                <table>
                    <thead>
                        <tr>
                            <th>Collaborateur</th>
                            <th>Expiration</th>
                            <th>État</th>
                            <th>Action</th>
                        </tr>
                    </thead>
                    <tbody>
                        {rows.map((r) => (
                            <tr key={r.id}>
                                <td>
                                    {r.name}
                                    <small>{r.email}</small>
                                </td>
                                <td>{date(r.expires_at)}</td>
                                <td>
                                    <span
                                        className={`badge ${r.used_at ? "paid" : r.revoked_at ? "cancelled" : new Date(r.expires_at.replace(" ", "T") + "Z") < new Date() ? "expired" : "pending"}`}
                                    >
                                        {r.used_at
                                            ? "Acceptée"
                                            : r.revoked_at
                                              ? "Révoquée"
                                              : new Date(
                                                      r.expires_at.replace(
                                                          " ",
                                                          "T",
                                                      ) + "Z",
                                                  ) < new Date()
                                                ? "Expirée"
                                                : "En attente"}
                                    </span>
                                </td>
                                <td>
                                    {!r.used_at && !r.revoked_at && (
                                        <button
                                            className="text-button"
                                            disabled={busy}
                                            onClick={() => revoke(r.id)}
                                        >
                                            Révoquer
                                        </button>
                                    )}
                                </td>
                            </tr>
                        ))}
                    </tbody>
                </table>
            </div>
        </section>
    );
}

export function AcceptInvitation({ token, onLogin, onBack }) {
    const [password, setPassword] = useState(""),
        [confirmation, setConfirmation] = useState(""),
        [error, setError] = useState(""),
        [busy, setBusy] = useState(false);
    async function submit(e) {
        e.preventDefault();
        setBusy(true);
        setError("");
        try {
            const d = await api("/invitations/accept", {
                method: "POST",
                body: { token, password, password_confirmation: confirmation },
            });
            history.replaceState(null, "", location.pathname);
            onLogin(d);
        } catch (e) {
            setError(e.message);
        } finally {
            setBusy(false);
        }
    }
    return (
        <div className="auth-page">
            <section className="auth-story">
                <h1>Rejoignez votre équipe.</h1>
                <p>
                    Votre invitation est personnelle. Choisissez votre mot de
                    passe pour accéder à votre entreprise.
                </p>
            </section>
            <section className="auth-form-section">
                <form className="auth-form" onSubmit={submit}>
                    <h2>Accepter l’invitation</h2>
                    <Field
                        label="Mot de passe"
                        type="password"
                        autoComplete="new-password"
                        minLength={12}
                        required
                        value={password}
                        onChange={(e) => setPassword(e.target.value)}
                    />
                    <Field
                        label="Confirmer le mot de passe"
                        type="password"
                        autoComplete="new-password"
                        required
                        value={confirmation}
                        onChange={(e) => setConfirmation(e.target.value)}
                    />
                    {error && (
                        <p className="error-box" role="alert">
                            {error}
                        </p>
                    )}
                    <button className="button primary" disabled={busy}>
                        Créer mon accès
                    </button>
                    <button
                        type="button"
                        className="text-button"
                        onClick={onBack}
                    >
                        Retour à la connexion
                    </button>
                </form>
            </section>
        </div>
    );
}
