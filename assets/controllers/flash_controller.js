import { Controller } from '@hotwired/stimulus';

// Ferme un message flash (RFL-25) : data-controller="flash", data-action="flash#close"
export default class extends Controller {
    close() {
        this.element.remove();
    }
}
