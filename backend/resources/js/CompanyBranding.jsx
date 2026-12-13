import React, { useEffect, useState } from "react";
import { api } from "./api";
import { Field } from "./Forms";

const defaultColor = "#5940c7";
const templates = [
    ["classic", "Classique", "Une présentation structurée"],
    ["modern", "Moderne", "Un en-tête de couleur"],
    ["minimal", "Minimal", "Des filets fins et plus d’espace"],
    ["signature", "Signature", "Un titre avec empattements"],
    ["compact", "Compact", "Des lignes resserrées pour les longues factures"],
];

export function brandingTheme(color) {
    if (!color || !/^#[\da-f]{6}$/i.test(color) || color === defaultColor) {
        return undefined;
    }
    let channels = color
        .slice(1)
        .match(/../g)
        .map((value) => parseInt(value, 16));
    function luminance() {
        return channels.reduce((total, channel, index) => {
            const value = channel / 255;
            const linear =
                value <= 0.04045
                    ? value / 12.92
                    : ((value + 0.055) / 1.055) ** 2.4;
            return total + [0.2126, 0.7152, 0.0722][index] * linear;
        }, 0);
    }
    while (luminance() > 0.16) {
        channels = channels.map((channel) => Math.floor(channel * 0.92));
    }
    const primary = `rgb(${channels.join(",")})`;
    return {
        "--primary": primary,
        "--brand-strong": `color-mix(in srgb, ${primary} 82%, black)`,
        "--brand-tint": `color-mix(in srgb, ${color} 12%, white)`,
        "--brand-line": `color-mix(in srgb, ${color} 23%, white)`,
        "--company-accent": color,
    };
}

function useLogoPreview(file) {
    const [url, setUrl] = useState("");
    useEffect(() => {
        if (!file) {
            setUrl("");
            return;
        }
        const next = URL.createObjectURL(file);
        setUrl(next);
        return () => URL.revokeObjectURL(next);
    }, [file]);
    return url;
}

export function CompanyBranding({ branding, canEdit, onSave }) {
    const [color, setColor] = useState(branding.accent_color);
    const [template, setTemplate] = useState(branding.invoice_template);
    const [footer, setFooter] = useState(branding.document_footer || "");
    const [logo, setLogo] = useState(null);
    const [removeLogo, setRemoveLogo] = useState(false);
    const [fileInput, setFileInput] = useState(0);
    const [busy, setBusy] = useState(false);
    const [error, setError] = useState("");
    const [success, setSuccess] = useState("");
    const logoUrl = useLogoPreview(logo) || (!removeLogo && branding.logo_url);
    const previewQuery = new URLSearchParams({ template, color });

    async function submit(event) {
        event.preventDefault();
        if (!canEdit || busy) return;
        setBusy(true);
        setError("");
        setSuccess("");
        try {
            const body = new FormData();
            body.set("accent_color", color);
            body.set("invoice_template", template);
            body.set("document_footer", footer);
            if (logo) body.set("logo", logo);
            if (removeLogo) body.set("remove_logo", "1");
            const saved = await api("/settings/branding", {
                method: "POST",
                body,
            });
            onSave(saved);
            setLogo(null);
            setRemoveLogo(false);
            setFileInput((next) => next + 1);
            setSuccess("Personnalisation enregistrée.");
        } catch (error) {
            setError(error.message);
        } finally {
            setBusy(false);
        }
    }

    return (
        <form
            className="panel settings-card branding-settings"
            onSubmit={submit}
        >
            <h2>Identité visuelle et documents</h2>
            <p>
                Personnalisez l’espace entreprise et l’apparence des factures et
                devis PDF.
            </p>
            <fieldset className="branding-fields" disabled={!canEdit || busy}>
                <div className="branding-options">
                    <div>
                        <h3>Logo de l’entreprise</h3>
                        {logoUrl && (
                            <img
                                className="company-logo-preview"
                                src={logoUrl}
                                alt="Logo de l’entreprise"
                            />
                        )}
                        <Field label="Importer un logo">
                            <input
                                key={fileInput}
                                type="file"
                                accept="image/png,image/jpeg,image/webp"
                                onChange={(event) => {
                                    const next = event.target.files[0];
                                    if (!next) return;
                                    if (next.size > 2 * 1024 * 1024) {
                                        event.target.value = "";
                                        setError(
                                            "Le logo doit peser 2 Mo maximum.",
                                        );
                                        return;
                                    }
                                    setError("");
                                    setLogo(next);
                                    setRemoveLogo(false);
                                    setSuccess("");
                                }}
                            />
                        </Field>
                        <p className="helper">
                            PNG, JPEG ou WebP. 2 Mo maximum. Pour le PDF,
                            privilégiez un fond clair ou transparent.
                        </p>
                        {(logo || branding.logo_url) && !removeLogo && (
                            <button
                                type="button"
                                className="button secondary small"
                                onClick={() => {
                                    setLogo(null);
                                    setRemoveLogo(Boolean(branding.logo_url));
                                    setFileInput((next) => next + 1);
                                }}
                            >
                                Retirer le logo
                            </button>
                        )}
                        {removeLogo && (
                            <button
                                type="button"
                                className="button secondary small"
                                onClick={() => setRemoveLogo(false)}
                            >
                                Annuler le retrait
                            </button>
                        )}
                    </div>
                    <div>
                        <h3>Couleur d’accent</h3>
                        <div className="branding-color">
                            <Field
                                label="Choisir la couleur"
                                type="color"
                                value={color}
                                onChange={(event) =>
                                    setColor(event.target.value)
                                }
                            />
                            <span>{color.toUpperCase()}</span>
                        </div>
                        <button
                            type="button"
                            className="button secondary small"
                            onClick={() => setColor(defaultColor)}
                        >
                            Rétablir le violet DigiCSN
                        </button>
                        <div
                            className="branding-sample"
                            style={brandingTheme(color)}
                            aria-hidden="true"
                        >
                            <span className="sample-nav">Vue d’ensemble</span>
                            <span className="button primary small">
                                Nouvelle facture
                            </span>
                        </div>
                    </div>
                </div>
                <fieldset className="branding-fields">
                    <legend>Modèle de facture et de devis</legend>
                    <div className="invoice-template-options">
                        {templates.map(([id, label, description]) => (
                            <label
                                className="invoice-template-option"
                                key={id}
                                style={brandingTheme(color)}
                            >
                                <input
                                    type="radio"
                                    name="invoice_template"
                                    value={id}
                                    checked={template === id}
                                    onChange={() => setTemplate(id)}
                                />
                                <span
                                    className={`invoice-template-sample template-${id}`}
                                    aria-hidden="true"
                                >
                                    <i />
                                    <i />
                                    <i />
                                </span>
                                <strong>{label}</strong>
                                <span>{description}</span>
                            </label>
                        ))}
                    </div>
                </fieldset>
                <Field label="Pied de page des documents (facultatif)">
                    <textarea
                        rows="3"
                        maxLength={400}
                        value={footer}
                        onChange={(event) => setFooter(event.target.value)}
                        placeholder="Coordonnées, conditions de règlement ou message de remerciement"
                    />
                </Field>
            </fieldset>
            {error && (
                <p className="error-box" role="alert">
                    {error}
                </p>
            )}
            {success && (
                <p className="info-banner" role="status">
                    {success}
                </p>
            )}
            <p className="helper">
                L’aperçu PDF utilise le modèle et la couleur sélectionnés, ainsi
                que le logo et le pied de page enregistrés.
            </p>
            <div className="security-actions">
                <a
                    className="button secondary"
                    href={`/api/v1/settings/branding/preview?${previewQuery}`}
                    target="_blank"
                    rel="noopener"
                >
                    Voir l’aperçu PDF
                </a>
                {canEdit && (
                    <button className="button primary" disabled={busy}>
                        {busy
                            ? "Enregistrement…"
                            : "Enregistrer la personnalisation"}
                    </button>
                )}
            </div>
        </form>
    );
}
