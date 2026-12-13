import React, { useEffect, useState } from "react";
import { api } from "./api";
import { Field } from "./Forms";
import { authenticatorQr } from "./authenticatorQr";

export function SecurityPanel() {
    const [data, setData] = useState(null),
        [password, setPassword] = useState(""),
        [code, setCode] = useState(""),
        [next, setNext] = useState(""),
        [confirmation, setConfirmation] = useState("");
    const [secret, setSecret] = useState(""),
        [recovery, setRecovery] = useState(""),
        [message, setMessage] = useState(""),
        [error, setError] = useState(""),
        [busy, setBusy] = useState(false);
    const refresh = () => api("/security").then(setData);
    useEffect(() => {
        refresh().catch((e) => setError(e.message));
    }, []);
    async function act(action) {
        setBusy(true);
        setError("");
        setMessage("");
        setRecovery("");
        try {
            const result = await api(`/security/${action}`, {
                method: "POST",
                body: {
                    current_password: password,
                    code,
                    password: next,
                    password_confirmation: confirmation,
                },
            });
            if (result.secret) setSecret(result.secret);
            else {
                setSecret("");
                setPassword("");
                setCode("");
                setNext("");
                setConfirmation("");
            }
            if (result.recovery_key) setRecovery(result.recovery_key);
            setMessage("Modification enregistrée.");
            await refresh();
        } catch (e) {
            setError(e.message);
        } finally {
            setBusy(false);
        }
    }
    const qr = React.useMemo(() => authenticatorQr(secret), [secret]);
    return (
        <div className="module-stack">
            <section className="panel settings-card">
                <h2>Sécurité de mon compte</h2>
                <p>
                    Ces réglages concernent votre compte personnel. Aucune
                    notification ni aucun email n’est envoyé.
                </p>
                {error && (
                    <p className="error-box" role="alert">
                        {error}
                    </p>
                )}
                {message && <p role="status">{message}</p>}
                <Field
                    label="Mot de passe actuel"
                    type="password"
                    autoComplete="current-password"
                    value={password}
                    onChange={(e) => setPassword(e.target.value)}
                />
                {(data?.two_factor_enabled || secret) && (
                    <Field
                        label="Code de votre application d’authentification"
                        autoComplete="one-time-code"
                        inputMode="numeric"
                        maxLength={6}
                        value={code}
                        onChange={(e) => setCode(e.target.value)}
                    />
                )}
                <h3>Changer le mot de passe</h3>
                <Field
                    label="Nouveau mot de passe (12 caractères minimum)"
                    type="password"
                    autoComplete="new-password"
                    value={next}
                    onChange={(e) => setNext(e.target.value)}
                />
                <Field
                    label="Confirmer le nouveau mot de passe"
                    type="password"
                    autoComplete="new-password"
                    value={confirmation}
                    onChange={(e) => setConfirmation(e.target.value)}
                />
                <button
                    className="button primary"
                    disabled={busy || next.length < 12 || next !== confirmation}
                    onClick={() => act("password")}
                >
                    Modifier et déconnecter les autres sessions
                </button>
            </section>
            <section className="panel settings-card">
                <h2>Clé de secours</h2>
                <p>
                    Cette clé permet de réinitialiser le mot de passe et la
                    double authentification si vous perdez vos accès.
                    Conservez-la dans un gestionnaire de mots de passe. Elle est
                    affichée une seule fois et utilisable une seule fois.
                </p>
                <p>
                    {data?.has_recovery_key
                        ? "Une clé de secours est configurée."
                        : "Aucune clé de secours configurée."}
                </p>
                <button
                    className="button secondary"
                    disabled={busy || !password}
                    onClick={() => act("recovery-key")}
                >
                    {data?.has_recovery_key
                        ? "Remplacer la clé de secours"
                        : "Générer une clé de secours"}
                </button>
                {recovery && (
                    <div className="info-banner">
                        <strong>
                            Copiez votre clé avant de quitter cette page :
                        </strong>
                        <p className="security-secret">{recovery}</p>
                        <button
                            className="button secondary"
                            onClick={() => {
                                const u = URL.createObjectURL(
                                    new Blob(
                                        [
                                            `DigiCSN — clé de secours personnelle\n${recovery}\n`,
                                        ],
                                        { type: "text/plain" },
                                    ),
                                );
                                const a = document.createElement("a");
                                a.href = u;
                                a.download = "digi-compta-cle-de-secours.txt";
                                a.click();
                                setTimeout(() => URL.revokeObjectURL(u), 1000);
                            }}
                        >
                            Télécharger ma clé
                        </button>
                    </div>
                )}
            </section>
            <section className="panel settings-card">
                <h2>Double authentification</h2>
                <p>
                    Utilisez une application comme Google Authenticator ou
                    Microsoft Authenticator. Activez d’abord une clé de secours.
                    Chaque code ne peut servir qu’une seule fois.
                </p>
                {secret ? (
                    <>
                        {qr && (
                            <>
                                <p>
                                    Dans Google Authenticator, appuyez sur « +
                                    », puis sur « Scanner un code QR ».
                                </p>
                                <svg
                                    className="security-qr"
                                    role="img"
                                    aria-label="Code QR de configuration DigiCSN"
                                    viewBox={`0 0 ${qr.size} ${qr.size}`}
                                    width="225"
                                    height="225"
                                    shapeRendering="crispEdges"
                                >
                                    <rect
                                        width={qr.size}
                                        height={qr.size}
                                        fill="#fff"
                                    />
                                    <path d={qr.path} fill="#000" />
                                </svg>
                            </>
                        )}
                        <details>
                            <summary>Saisir la clé manuellement</summary>
                            <p>
                                Ajoutez un compte nommé DigiCSN, choisissez «
                                basé sur le temps » et saisissez cette clé.
                            </p>
                            <p className="security-secret">{secret}</p>
                        </details>
                        <p>
                            Saisissez le code à six chiffres dans le champ en
                            haut de cette page.
                        </p>
                        <button
                            className="button primary"
                            disabled={busy || code.length !== 6}
                            onClick={() => act("two-factor/enable")}
                        >
                            Confirmer l’activation
                        </button>
                    </>
                ) : (
                    <button
                        className="button secondary"
                        disabled={
                            busy ||
                            !password ||
                            (!data?.two_factor_enabled &&
                                !data?.has_recovery_key)
                        }
                        onClick={() =>
                            act(
                                data?.two_factor_enabled
                                    ? "two-factor-disable"
                                    : "two-factor/setup",
                            )
                        }
                    >
                        {data?.two_factor_enabled
                            ? "Désactiver la double authentification"
                            : "Configurer la double authentification"}
                    </button>
                )}
            </section>
            <section className="panel settings-card">
                <h2>Sessions connectées</h2>
                <p>
                    La révocation conserve cette session et déconnecte toutes
                    les autres.
                </p>
                {data?.sessions.map((s, i) => (
                    <p key={i}>
                        <strong>
                            {s.current ? "Cet appareil" : "Autre appareil"}
                        </strong>{" "}
                        · {s.ip_address} ·{" "}
                        {new Date(s.last_activity * 1000).toLocaleString(
                            "fr-SN",
                        )}
                        <br />
                        {s.user_agent}
                    </p>
                ))}
                <button
                    className="button secondary"
                    disabled={busy || !password}
                    onClick={() => act("revoke-sessions")}
                >
                    Déconnecter les autres sessions
                </button>
            </section>
        </div>
    );
}

export function RecoveryForm({ onBack }) {
    const [form, setForm] = useState({
            email: "",
            recovery_key: "",
            password: "",
            password_confirmation: "",
        }),
        [error, setError] = useState(""),
        [done, setDone] = useState(false),
        [busy, setBusy] = useState(false);
    async function submit(e) {
        e.preventDefault();
        setBusy(true);
        setError("");
        try {
            await api("/account/recover", { method: "POST", body: form });
            setDone(true);
            setForm({});
        } catch (e) {
            setError(e.message);
        } finally {
            setBusy(false);
        }
    }
    return (
        <>
            <h2>Récupérer mon accès</h2>
            {done ? (
                <p role="status">
                    Mot de passe réinitialisé. La clé est consommée et la double
                    authentification désactivée. Reconnectez-vous puis
                    configurez à nouveau votre sécurité.
                </p>
            ) : (
                <form onSubmit={submit}>
                    <p>
                        Utilisez la clé personnelle conservée depuis la page
                        Sécurité. Cette action déconnectera tous vos appareils.
                    </p>
                    {[
                        ["email", "Adresse email", "email"],
                        ["recovery_key", "Clé de secours", "password"],
                        ["password", "Nouveau mot de passe", "password"],
                        [
                            "password_confirmation",
                            "Confirmer le nouveau mot de passe",
                            "password",
                        ],
                    ].map(([key, label, type]) => (
                        <Field
                            key={key}
                            label={label}
                            type={type}
                            required
                            autoComplete={
                                key === "email" ? "username" : "new-password"
                            }
                            minLength={
                                key.startsWith("password") ? 12 : undefined
                            }
                            value={form[key]}
                            onChange={(e) =>
                                setForm({ ...form, [key]: e.target.value })
                            }
                        />
                    ))}
                    {error && (
                        <p className="error-box" role="alert">
                            {error}
                        </p>
                    )}
                    <button className="button primary" disabled={busy}>
                        Réinitialiser mon accès
                    </button>
                </form>
            )}
            <button className="text-button" onClick={onBack}>
                Retour à la connexion
            </button>
        </>
    );
}
