export async function api(path, options = {}) {
    const multipart = options.body instanceof FormData;
    const headers = { Accept: "application/json" };
    if (!multipart) headers["Content-Type"] = "application/json";
    if (options.method && options.method !== "GET") {
        const csrf = await fetch("/api/v1/csrf", {
            headers: { Accept: "application/json" },
        });
        headers["X-CSRF-TOKEN"] = (await csrf.json()).token;
    }
    const response = await fetch(`/api/v1${path}`, {
        ...options,
        headers,
        body: multipart
            ? options.body
            : options.body ? JSON.stringify(options.body) : undefined,
    });
    const data = await response.json().catch(() => ({}));
    if (!response.ok) {
        if (response.status === 401 && path !== "/me")
            window.dispatchEvent(new Event("digi:session-expired"));
        const error = new Error(
            Object.values(data.errors || {}).flat()[0] ||
                data.message ||
                "Une erreur est survenue. Réessayez.",
        );
        error.status = response.status;
        throw error;
    }
    return data;
}
export const money = (value) =>
    `${new Intl.NumberFormat("fr-SN", { maximumFractionDigits: 0 }).format(Number(value || 0))} FCFA`;
export const shortMoney = (value) =>
    new Intl.NumberFormat("fr-SN", {
        notation: "compact",
        maximumFractionDigits: 1,
    }).format(value);
export const today = () =>
    new Date().toLocaleDateString("en-CA", { timeZone: "Africa/Dakar" });
export const date = (value) =>
    value
        ? new Date(
              `${String(value).slice(0, 10)}T12:00:00Z`,
          ).toLocaleDateString("fr-SN", {
              day: "2-digit",
              month: "short",
              year: "numeric",
          })
        : "—";
export function subscriptionAccess(company, active) {
    const trial = company.subscription_status === "trial";
    const endsAt = trial ? company.trial_ends_at : company.subscription_ends_at;
    const timestamp = endsAt?.replace(" ", "T");
    const suspended = company.subscription_status === "suspended";
    const expired =
        !suspended &&
        (active === undefined
            ? Boolean(
                  timestamp &&
                      Date.parse(
                          /(?:Z|[+-]\d{2}:\d{2})$/i.test(timestamp)
                              ? timestamp
                              : `${timestamp}Z`,
                      ) < Date.now(),
              )
            : !active);

    return {
        expired,
        label: suspended
            ? "Accès suspendu"
            : expired
              ? trial
                  ? "Essai expiré"
                  : "Abonnement expiré"
              : trial
                ? "Période d’essai"
                : "Abonnement actif",
        detail: endsAt && !suspended
            ? `${expired ? "Échu le" : "Jusqu’au"} ${date(endsAt)}`
            : "",
        restricted: suspended || expired,
    };
}
export function status(invoice) {
    if (invoice.status === "issued" && invoice.due_date < today())
        return "overdue";
    if (invoice.status === "issued" && invoice.paid > 0) return "partial";
    return invoice.status;
}
export const statuses = {
    draft: "Brouillon",
    pending: "À valider",
    issued: "En attente",
    partial: "Partiellement payée",
    paid: "Soldée",
    overdue: "En retard",
};
export const roles = {
    owner: "Propriétaire",
    accountant: "Comptable",
    sales: "Commercial",
    viewer: "Lecture seule",
};
