const steps = {
  invoice: {
    title: "Préparez votre facture.",
    text: "Choisissez votre client, ajoutez vos prestations et vérifiez le total en FCFA.",
    status: "Brouillon",
    tone: "draft",
    action: "Prête à soumettre",
  },
  review: {
    title: "Soumettez-la à validation.",
    text: "Le responsable contrôle le document selon le circuit de validation défini pour votre équipe.",
    status: "En validation",
    tone: "pending",
    action: "Décision du responsable",
  },
  payment: {
    title: "Enregistrez le règlement.",
    text: "Lorsque le client règle la facture, enregistrez le paiement dans DigiCSN. Le reste à encaisser est recalculé.",
    status: "Payée",
    tone: "paid",
    action: "Solde dans cette simulation : 0 FCFA",
  },
};

const tabs = [...document.querySelectorAll("[role=tab]")];
const panel = document.querySelector("#product-preview");
const motion = window.matchMedia("(prefers-reduced-motion: reduce)");
let transition;
function activate(tab) {
  const step = steps[tab.dataset.step];
  for (const item of tabs) {
    item.setAttribute("aria-selected", String(item === tab));
    item.tabIndex = item === tab ? 0 : -1;
  }
  panel.setAttribute("aria-labelledby", tab.id);
  panel.querySelector("#step-title").textContent = step.title;
  panel.querySelector("#step-text").textContent = step.text;
  const status = panel.querySelector("#step-status");
  status.textContent = step.status;
  status.className = "status " + step.tone;
  panel.querySelector("#step-action").textContent = step.action;
  transition?.cancel();
  if (!motion.matches) {
    transition = panel.animate(
      [
        { opacity: 0.55, transform: "translateY(6px)" },
        { opacity: 1, transform: "translateY(0)" },
      ],
      { duration: 250, easing: "ease-out" },
    );
  }
}
tabs.forEach((tab, index) => {
  tab.addEventListener("click", () => activate(tab));
  tab.addEventListener("keydown", (event) => {
    const destinations = {
      ArrowLeft: (index + tabs.length - 1) % tabs.length,
      ArrowRight: (index + 1) % tabs.length,
      Home: 0,
      End: tabs.length - 1,
    };
    if (!Object.hasOwn(destinations, event.key)) return;
    event.preventDefault();
    const next = tabs[destinations[event.key]];
    activate(next);
    next.focus();
  });
});

if ("IntersectionObserver" in window && !motion.matches) {
  const observer = new IntersectionObserver(
    (entries) => {
      for (const entry of entries) {
        if (!entry.isIntersecting) continue;
        observer.unobserve(entry.target);
        if (!motion.matches) {
          entry.target.animate(
            [
              { opacity: 0.45, transform: "translateY(15px)" },
              { opacity: 1, transform: "translateY(0)" },
            ],
            { duration: 480, easing: "cubic-bezier(.2,.72,.24,1)" },
          );
        }
      }
    },
    { threshold: 0.12 },
  );
  document
    .querySelectorAll("[data-reveal]")
    .forEach((item) => observer.observe(item));
}
