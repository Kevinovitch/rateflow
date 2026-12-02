import { Controller } from '@hotwired/stimulus';

// Inverse les devises source et cible du formulaire de conversion (RFL-27), sans rechargement.
// data-controller="swap" sur le formulaire, data-swap-target="source" / "target" sur les deux listes,
// data-action="swap#swap" sur le bouton. Le bouton est caché tant que ce contrôleur n'est pas
// connecté : sans JavaScript, il n'apparaît pas et le formulaire reste utilisable.
export default class extends Controller {
    static targets = ['source', 'target', 'button'];

    connect() {
        this.buttonTarget.hidden = false;
    }

    swap() {
        [this.sourceTarget.value, this.targetTarget.value] = [this.targetTarget.value, this.sourceTarget.value];
    }
}
