import React, { useState } from "react";
import { api } from "./api";
import { Field } from "./Forms";
import { DataTable, Panel, Feedback, useModule, button } from "./Modules";

const kinds = {
    invoices: "Factures",
    quotes: "Devis",
    purchases: "Achats",
    expenses: "Dépenses",
};

function EstablishmentSelect({ establishments, value, onChange, empty }) {
    return (
        <select
            value={value ?? ""}
            onChange={(event) =>
                onChange(event.target.value ? Number(event.target.value) : null)
            }
        >
            <option value="">{empty}</option>
            {establishments.map(({ id, name }) => (
                <option key={id} value={id}>
                    {name}
                </option>
            ))}
        </select>
    );
}

function DocumentEditor({ path, title, directory, close, reload }) {
    const m = useModule(path);
    const [changes, setChanges] = useState({});
    if (!m.data) return <Feedback m={m} />;
    const form = { ...m.data, ...changes };
    const compatible = directory.members.filter(
        (member) =>
            member.establishment_id === null ||
            member.establishment_id === form.establishment_id,
    );
    return (
        <Panel title={title}>
            <Feedback m={m} />
            <form
                className="module-stack"
                onSubmit={async (event) => {
                    event.preventDefault();
                    try {
                        await m.act(path, form, "PUT");
                        await reload();
                        close();
                    } catch {
                        /* Feedback renders the request error. */
                    }
                }}
            >
                <Field label="Établissement">
                    <EstablishmentSelect
                        establishments={directory.establishments}
                        value={form.establishment_id}
                        empty="Sans établissement"
                        onChange={(id) =>
                            setChanges({
                                ...changes,
                                establishment_id: id,
                                users: form.users.filter((user) =>
                                    directory.members.some(
                                        (member) =>
                                            member.user_id === user &&
                                            (member.establishment_id === null ||
                                                member.establishment_id === id),
                                    ),
                                ),
                            })
                        }
                    />
                </Field>
                <label>
                    <input
                        type="checkbox"
                        checked={form.restricted}
                        onChange={(event) =>
                            setChanges({
                                ...changes,
                                restricted: event.target.checked,
                            })
                        }
                    />{" "}
                    Limiter ce document aux collaborateurs sélectionnés
                </label>
                {form.restricted && (
                    <fieldset>
                        <legend>Collaborateurs autorisés</legend>
                        {compatible.map((member) => (
                            <div key={member.id}>
                                <label>
                                    <input
                                        type="checkbox"
                                        checked={form.users.includes(
                                            member.user_id,
                                        )}
                                        onChange={(event) => {
                                            const users = event.target.checked
                                                ? [
                                                      ...form.users,
                                                      member.user_id,
                                                  ]
                                                : form.users.filter(
                                                      (id) =>
                                                          id !== member.user_id,
                                                  );
                                            setChanges({ ...changes, users });
                                        }}
                                    />{" "}
                                    {member.name}
                                </label>
                            </div>
                        ))}
                        {!compatible.length && (
                            <p>
                                Le propriétaire est le seul à pouvoir accéder à
                                ce document.
                            </p>
                        )}
                    </fieldset>
                )}
                <div className="module-toolbar">
                    <button className="button primary" disabled={m.busy}>
                        Enregistrer
                    </button>
                    <button
                        type="button"
                        className="button secondary"
                        onClick={close}
                    >
                        Fermer
                    </button>
                </div>
            </form>
        </Panel>
    );
}

export function DocumentAccessPanel() {
    const directory = useModule("/document-access");
    const [name, setName] = useState("");
    const [kind, setKind] = useState("invoices");
    const [search, setSearch] = useState("");
    const [query, setQuery] = useState("");
    const [page, setPage] = useState(1);
    const [current, setCurrent] = useState(null);
    const documents = useModule(
        `/document-access/${kind}?` + new URLSearchParams({ page, q: query }),
    );
    const data = directory.data;
    if (!data) return <Feedback m={directory} />;
    return (
        <div className="module-stack">
            <Feedback m={directory} />
            <Panel title="Établissements">
                <form
                    className="module-toolbar"
                    onSubmit={async (event) => {
                        event.preventDefault();
                        try {
                            await directory.act(
                                "/document-access/establishments",
                                { name: name.trim() },
                            );
                            setName("");
                        } catch {
                            /* Feedback renders the request error. */
                        }
                    }}
                >
                    <Field label="Nom de l’établissement">
                        <input
                            value={name}
                            onChange={(event) => setName(event.target.value)}
                            required
                            maxLength={120}
                        />
                    </Field>
                    <button
                        className="button primary"
                        disabled={directory.busy || !name.trim()}
                    >
                        Ajouter
                    </button>
                </form>
                <DataTable
                    headers={["Collaborateur", "Établissement accessible"]}
                    empty={!data.members.length}
                >
                    {data.members.map((member) => (
                        <tr key={member.id}>
                            <td>{member.name}</td>
                            <td>
                                <EstablishmentSelect
                                    establishments={data.establishments}
                                    value={member.establishment_id}
                                    empty="Tous les établissements"
                                    onChange={(id) =>
                                        directory
                                            .act(
                                                `/document-access/members/${member.id}`,
                                                { establishment_id: id },
                                                "PUT",
                                            )
                                            .catch(() => {})
                                    }
                                />
                            </td>
                        </tr>
                    ))}
                </DataTable>
            </Panel>
            <Panel
                title="Accès aux documents"
                note="Les autorisations s’ajoutent aux règles du rôle et de l’établissement. Le propriétaire conserve l’accès à tous les documents. Les modules de synthèse à l’échelle de l’entreprise sont réservés aux membres qui peuvent voir tous ses documents."
            >
                <Feedback m={documents} />
                <form
                    className="module-toolbar"
                    onSubmit={(event) => {
                        event.preventDefault();
                        setPage(1);
                        setQuery(search.trim());
                        setCurrent(null);
                    }}
                >
                    <Field label="Type de document">
                        <select
                            value={kind}
                            onChange={(event) => {
                                setKind(event.target.value);
                                setSearch("");
                                setQuery("");
                                setPage(1);
                                setCurrent(null);
                            }}
                        >
                            {Object.entries(kinds).map(([value, label]) => (
                                <option key={value} value={value}>
                                    {label}
                                </option>
                            ))}
                        </select>
                    </Field>
                    <Field label="Référence ou numéro interne">
                        <input
                            type="search"
                            value={search}
                            maxLength={120}
                            onChange={(event) => setSearch(event.target.value)}
                        />
                    </Field>
                    <button className="button secondary">Rechercher</button>
                </form>
                {documents.data && (
                    <>
                        <DataTable
                            headers={[
                                "Document",
                                "Établissement",
                                "Accès",
                                "Actions",
                            ]}
                            empty={!documents.data.data.length}
                        >
                            {documents.data.data.map((doc) => (
                                <tr key={doc.id}>
                                    <td>{doc.label || `#${doc.id}`}</td>
                                    <td>
                                        {data.establishments.find(
                                            (item) =>
                                                item.id ===
                                                doc.establishment_id,
                                        )?.name || "Sans établissement"}
                                    </td>
                                    <td>
                                        {doc.restricted
                                            ? "Sur autorisation"
                                            : "Selon le rôle et l’établissement"}
                                    </td>
                                    <td>
                                        {button("Modifier l’accès", () =>
                                            setCurrent(doc),
                                        )}
                                    </td>
                                </tr>
                            ))}
                        </DataTable>
                        <div className="module-toolbar">
                            {button(
                                "Précédent",
                                () => setPage(page - 1),
                                page <= 1,
                            )}
                            <span>
                                Page {page} / {documents.data.last_page}
                            </span>
                            {button(
                                "Suivant",
                                () => setPage(page + 1),
                                page >= documents.data.last_page,
                            )}
                        </div>
                    </>
                )}
            </Panel>
            {current && (
                <DocumentEditor
                    key={`${kind}/${current.id}`}
                    path={`/document-access/${kind}/${current.id}`}
                    title={`Accès · ${current.label || "#" + current.id}`}
                    directory={data}
                    close={() => setCurrent(null)}
                    reload={documents.reload}
                />
            )}
        </div>
    );
}
