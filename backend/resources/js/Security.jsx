import React, { useEffect, useState } from "react";
import { api } from "./api";
import { Field, Modal } from "./Forms";
import { authenticatorQr } from "./authenticatorQr";

const securityActions = {
    "two-factor/setup": {
        title: "Configurer la double authentification",
        submit: "Afficher le QR code",
        subtitle: "Saisissez votre mot de passe actuel pour afficher le QR code à scanner.",
    },
    "two-factor-disable": {
        title: "Désactiver la double authentification",
        success: "La double authentification est désactivée.",
    },
    "two-factor/enable": {
        success: "La double authentification est active.",
    },
    "recovery-key": {
        success: "Votre nouvelle clé de secours est prête.",
    },
    password: {
        title: "Changer le mot de passe",
        submit: "Enregistrer le nouveau mot de passe",
        success:
            "Votre mot de passe a été modifié. Les autres sessions ont été déconnectées.",
    },
    "revoke-sessions": {
        title: "Déconnecter les autres sessions",
        success: "Les autres sessions ont été déconnectées.",
    },
};

function AuthenticatorCodeField({ value, onChange }) {
    return (
        <Field
            label="Code à 6 chiffres"
            autoComplete="one-time-code"
            inputMode="numeric"
            value={value}
            onChange={(event) =>
                onChange(event.target.value.replace(/[^0-9]/g, "").slice(0, 6))
            }
        />
    );
}

function SecurityConfirmation({
    action,
    recoveryExists,
    twoFactorEnabled,
    busy,
    error,
    close,
    submit,
}) {
    const [password, setPassword] = useState("");
    const [code, setCode] = useState("");
    const [next, setNext] = useState("");
    const [confirmation, setConfirmation] = useState("");
    const changingPassword = action === "password";
    const { title, subtitle, submit: submitLabel = title } =
        action === "recovery-key"
            ? {
                  title: recoveryExists
                      ? "Remplacer la clé de secours"
                      : "Générer une clé de secours",
              }
            : securityActions[action];

    return (
        <Modal title={title} subtitle={subtitle} close={close}>
            <form
                className="record-form security-confirmation"
                onSubmit={(event) => {
                    event.preventDefault();
                    submit({
                        current_password: password,
                        code,
                        ...(changingPassword && {
                            password: next,
                            password_confirmation: confirmation,
                        }),
                    });
                }}
            >
                {error && (
                    <p className="error-box" role="alert">
                        {error}
                    </p>
                )}
                {action === "recovery-key" && recoveryExists && (
                    <p>La nouvelle clé rendra l’ancienne inutilisable.</p>
                )}
                {["revoke-sessions", "password"].includes(action) && (
                    <p>
                        Cette action déconnectera les autres appareils. Cette
                        session restera ouverte.
                    </p>
                )}
                <Field
                    label="Mot de passe actuel"
                    type="password"
                    autoComplete="current-password"
                    autoFocus
                    value={password}
                    onChange={(event) => setPassword(event.target.value)}
                    required
                />
                {twoFactorEnabled && (
                    <AuthenticatorCodeField value={code} onChange={setCode} />
                )}
                {changingPassword && (
                    <>
                        <Field
                            label="Nouveau mot de passe (12 caractères minimum)"
                            type="password"
                            autoComplete="new-password"
                            value={next}
                            onChange={(event) => setNext(event.target.value)}
                            minLength={12}
                            required
                        />
                        <Field
                            label="Confirmer le nouveau mot de passe"
                            type="password"
                            autoComplete="new-password"
                            value={confirmation}
                            onChange={(event) =>
                                setConfirmation(event.target.value)
                            }
                            required
                        />
                        {confirmation && next !== confirmation && (
                            <p>
                                Les deux mots de passe doivent être identiques.
                            </p>
                        )}
                    </>
                )}
                <div className="modal-actions">
                    <button
                        type="button"
                        className="button secondary"
                        onClick={close}
                        disabled={busy}
                    >
                        Annuler
                    </button>
                    <button
                        className="button primary"
                        disabled={
                            busy ||
                            !password ||
                            (twoFactorEnabled && code.length !== 6) ||
                            (changingPassword &&
                                (next.length < 12 || next !== confirmation))
                        }
                    >
                        {busy ? "En cours…" : submitLabel}
                    </button>
                </div>
            </form>
        </Modal>
    );
}

function downloadRecoveryKey(recovery) {
    const url = URL.createObjectURL(
        new Blob([`DigiCSN — clé de secours personnelle\n${recovery}\n`], {
            type: "text/plain",
        }),
    );
    const link = document.createElement("a");
    link.href = url;
    link.download = "digi-compta-cle-de-secours.txt";
    link.click();
    setTimeout(() => URL.revokeObjectURL(url), 1000);
}

export function SecurityPanel() {
    const [data, setData] = useState(null);
    const [action, setAction] = useState("");
    const [secret, setSecret] = useState("");
    const [code, setCode] = useState("");
    const [recovery, setRecovery] = useState("");
    const [message, setMessage] = useState("");
    const [error, setError] = useState("");
    const [loadError, setLoadError] = useState("");
    const [busy, setBusy] = useState(false);

    async function refresh() {
        setLoadError("");
        try {
            setData(await api("/security"));
        } catch (error) {
            setLoadError(error.message);
        }
    }

    useEffect(() => {
        refresh();
    }, []);

    function open(action) {
        setError("");
        setMessage("");
        setAction(action);
    }

    function clearSetup() {
        setError("");
        setSecret("");
        setCode("");
    }

    async function act(action, body) {
        setBusy(true);
        setError("");
        setMessage("");
        try {
            const result = await api(`/security/${action}`, {
                method: "POST",
                body,
            });
            setAction("");
            setSecret(result.secret || "");
            setCode("");
            if (result.recovery_key) setRecovery(result.recovery_key);
            setMessage(securityActions[action].success || "");
            if (!result.secret) await refresh();
        } catch (error) {
            setError(error.message);
        } finally {
            setBusy(false);
        }
    }

    const qr = React.useMemo(() => authenticatorQr(secret), [secret]);
    const enabled = data?.two_factor_enabled;
    const otherSessions = data?.sessions.some((session) => !session.current);

    return (
        <div className="module-stack account-security">
            {loadError && (
                <div className="error-box" role="alert">
                    <p>{loadError}</p>
                    <button className="button secondary" onClick={refresh}>
                        Réessayer
                    </button>
                </div>
            )}
            {!data && !loadError && (
                <p role="status">Chargement des réglages…</p>
            )}
            {message && (
                <p className="info-banner" role="status">
                    {message}
                </p>
            )}
            {data && (
                <>
                    <section className="panel settings-card">
                        <div className="security-card-heading">
                            <h2>Double authentification</h2>
                            <span
                                className={`security-status${enabled ? " is-active" : ""}`}
                            >
                                {enabled ? "Activée" : "Désactivée"}
                            </span>
                        </div>
                        {secret ? (
                            <div className="security-enrollment">
                                <div>
                                    <h3>
                                        1. Ajoutez DigiCSN dans votre
                                        application
                                    </h3>
                                    {qr && (
                                        <>
                                            <p>
                                                Dans Google Authenticator,
                                                appuyez sur « + », puis sur «
                                                Scanner un code QR ».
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
                                    <details open={!qr || undefined}>
                                        <summary>
                                            Saisir la clé manuellement
                                        </summary>
                                        <p>
                                            Ajoutez un compte nommé DigiCSN,
                                            choisissez « basé sur le temps » et
                                            saisissez cette clé.
                                        </p>
                                        <p className="security-secret">
                                            {secret}
                                        </p>
                                    </details>
                                </div>
                                <form
                                    onSubmit={(event) => {
                                        event.preventDefault();
                                        if (code.length === 6 && !busy)
                                            act("two-factor/enable", { code });
                                    }}
                                >
                                    <h3>2. Confirmez l’activation</h3>
                                    <p>
                                        Saisissez le code affiché par votre
                                        application. Le QR code est valable 10
                                        minutes.
                                    </p>
                                    <AuthenticatorCodeField
                                        value={code}
                                        onChange={(value) => {
                                            setCode(value);
                                            setError("");
                                        }}
                                    />
                                    {error && (
                                        <p className="error-box" role="alert">
                                            {error}
                                        </p>
                                    )}
                                    <div className="security-actions">
                                        <button
                                            className="button primary"
                                            disabled={busy || code.length !== 6}
                                        >
                                            {busy
                                                ? "Vérification…"
                                                : "Confirmer l’activation"}
                                        </button>
                                        <button
                                            type="button"
                                            className="button secondary"
                                            onClick={clearSetup}
                                            disabled={busy}
                                        >
                                            Annuler la configuration
                                        </button>
                                    </div>
                                </form>
                            </div>
                        ) : (
                            <>
                                <p>
                                    {enabled
                                        ? "Un code de votre application est demandé à chaque nouvelle connexion."
                                        : "Ajoutez un code de connexion généré par Google Authenticator ou Microsoft Authenticator."}
                                </p>
                                {enabled ? (
                                    <button
                                        className="button secondary"
                                        disabled={busy}
                                        onClick={() =>
                                            open("two-factor-disable")
                                        }
                                    >
                                        Désactiver la double authentification
                                    </button>
                                ) : data.has_recovery_key ? (
                                    <button
                                        className="button primary"
                                        disabled={busy}
                                        onClick={() => open("two-factor/setup")}
                                    >
                                        Configurer la double authentification
                                    </button>
                                ) : (
                                    <a
                                        className="button primary"
                                        href="#account-recovery-key"
                                    >
                                        Configurer d’abord une clé de secours
                                    </a>
                                )}
                            </>
                        )}
                    </section>
                    <section
                        className="panel settings-card"
                        id="account-recovery-key"
                    >
                        <div className="security-card-heading">
                            <h2>Clé de secours</h2>
                            <span
                                className={`security-status${data.has_recovery_key ? " is-active" : ""}`}
                            >
                                {data.has_recovery_key
                                    ? "Configurée"
                                    : "À configurer"}
                            </span>
                        </div>
                        <p>
                            Utilisez cette clé pour récupérer votre compte si
                            vous perdez l’accès à votre mot de passe ou à votre
                            application. Elle est utilisable une seule fois.
                        </p>
                        {recovery ? (
                            <div className="info-banner security-key">
                                <strong>
                                    Conservez cette clé avant de quitter la
                                    page. Elle ne sera plus affichée.
                                </strong>
                                <p className="security-secret">{recovery}</p>
                                <div className="security-actions">
                                    <button
                                        className="button secondary"
                                        onClick={() =>
                                            downloadRecoveryKey(recovery)
                                        }
                                    >
                                        Télécharger ma clé
                                    </button>
                                    <button
                                        className="button secondary"
                                        onClick={() => setRecovery("")}
                                    >
                                        Masquer la clé
                                    </button>
                                </div>
                            </div>
                        ) : (
                            <button
                                className="button secondary"
                                disabled={busy}
                                onClick={() => open("recovery-key")}
                            >
                                {data.has_recovery_key
                                    ? "Remplacer la clé de secours"
                                    : "Générer une clé de secours"}
                            </button>
                        )}
                    </section>
                    <section className="panel settings-card">
                        <h2>Mot de passe</h2>
                        <p>
                            Utilisez un mot de passe unique d’au moins 12
                            caractères.
                        </p>
                        <button
                            className="button secondary"
                            disabled={busy}
                            onClick={() => open("password")}
                        >
                            Changer le mot de passe
                        </button>
                    </section>
                    <section className="panel settings-card">
                        <h2>Sessions connectées</h2>
                        {data.sessions.length ? (
                            <ul className="security-sessions">
                                {data.sessions.map((session, index) => (
                                    <li key={index}>
                                        <strong>
                                            {session.current
                                                ? "Cet appareil"
                                                : "Autre appareil"}
                                        </strong>
                                        <span>
                                            {session.ip_address} ·{" "}
                                            {new Date(
                                                session.last_activity * 1000,
                                            ).toLocaleString("fr-SN")}
                                        </span>
                                        {session.user_agent && (
                                            <details>
                                                <summary>
                                                    Détails du navigateur
                                                </summary>
                                                <span>
                                                    {session.user_agent}
                                                </span>
                                            </details>
                                        )}
                                    </li>
                                ))}
                            </ul>
                        ) : (
                            <p>Aucune session à afficher.</p>
                        )}
                        {otherSessions && (
                            <button
                                className="button secondary"
                                disabled={busy}
                                onClick={() => open("revoke-sessions")}
                            >
                                Déconnecter les autres sessions
                            </button>
                        )}
                    </section>
                </>
            )}
            {action && (
                <SecurityConfirmation
                    action={action}
                    recoveryExists={data.has_recovery_key}
                    twoFactorEnabled={enabled}
                    busy={busy}
                    error={error}
                    close={(event) => {
                        if (busy) event?.preventDefault();
                        else setAction("");
                    }}
                    submit={(body) => act(action, body)}
                />
            )}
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
