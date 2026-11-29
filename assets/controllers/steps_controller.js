import { Controller } from '@hotwired/stimulus';

/*
 * Parcours en plusieurs étapes dans une fenêtre pop-up.
 *
 * Panneaux, dans l'ordre : 0 annonce → 1 principe → 2 règles → 3 avertissement.
 * Les étapes 1 et 2 se parcourent librement ; la SEULE validation se fait à la
 * fin (étape 3).
 *
 * - « Valider et choisir mon accès » reste désactivé tant que la case de
 *   l'étape 3 n'est pas cochée. Il ferme la fenêtre et émet « steps:accepte » :
 *   le formulaire de billetterie choisit alors l'accès au direct.
 * - Une fois validé, le parcours est mémorisé pour la durée de la visite
 *   (sessionStorage) : si on rouvre la fenêtre, « Acheter un accès au direct »
 *   mène directement à la dernière étape.
 * - À la fermeture de la fenêtre, on revient à l'annonce.
 *
 * L'achat se fait dans le formulaire, qui redemande la case : le serveur la vérifie.
 */
export default class extends Controller {
    static targets = ['panel', 'check', 'next'];
    static values = { storageKey: String };

    connect() {
        this.index = 0;
        this.show(0, false);
    }

    start() {
        this.show(this.validated() ? this.panelTargets.length - 1 : 1);
    }

    next() {
        this.show(Math.min(this.index + 1, this.panelTargets.length - 1));
    }

    finish(event) {
        this.remember();
        this.element.close();
        this.dispatch('accepte', { detail: { billet: event.params.billet } });
    }

    back() {
        this.show(Math.max(this.index - 1, 0));
    }

    // Active « Continuer » quand la case du panneau est cochée
    sync(event) {
        if (!(event.target instanceof HTMLInputElement) || event.target.type !== 'checkbox') return;

        const panel = event.target.closest('[data-steps-target="panel"]');
        const button = panel?.querySelector('[data-steps-target="next"]');
        if (button) button.disabled = !event.target.checked;
    }

    // Fermeture de la fenêtre : retour à l'annonce
    reset() {
        if (!this.validated()) {
            this.checkTargets.forEach((box) => (box.checked = false));
            this.nextTargets.forEach((button) => (button.disabled = true));
        }
        this.show(0, false);
    }

    show(index, focus = true) {
        this.index = index;
        this.panelTargets.forEach((panel, i) => (panel.hidden = i !== index));

        const panel = this.panelTargets[index];

        if (focus) {
            // le lecteur d'écran annonce le nouveau titre
            const heading = panel.querySelector('h2');
            heading?.focus({ preventScroll: true });
            this.element.scrollTo?.({ top: 0 });
        }
    }

    // --- mémoire de la visite --------------------------------------------------

    validated() {
        try {
            return sessionStorage.getItem(this.storageKeyValue) === '1';
        } catch (e) {
            return false;
        }
    }

    remember() {
        try {
            sessionStorage.setItem(this.storageKeyValue, '1');
        } catch (e) {
            // ignoré : il faudra simplement recommencer à la prochaine ouverture
        }
    }
}
