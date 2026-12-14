export function initNavigator() {
    // The reader's local calendar date may differ from the server's UTC date.
    const now = new Date();
    const today = new Date(now.getTime() - now.getTimezoneOffset() * 60000).toISOString().slice(0, 10);
    document.querySelectorAll('[data-research-today]').forEach(input => { input.value = today; });

    const form = document.querySelector('.mf-nav-save');
    if (!form) return;
    const destination = form.elements.namedItem('destination');
    const updateDestination = () => {
        form.elements.namedItem('name').required = destination.value === 'new';
        form.elements.namedItem('collection')?.setAttribute('list', `collections-${destination.value}`);
    };
    destination.addEventListener('change', updateDestination);
    updateDestination();

    const excerpt = form.querySelector('[data-nav-excerpt]');
    if (!excerpt) return;
    const button = form.querySelector('[data-use-selection]');
    const passage = form.elements.namedItem('passage');
    let selected = '';
    // Keep the selection when focus moves to the button (including keyboard activation).
    document.addEventListener('selectionchange', () => {
        const selection = window.getSelection();
        if (selection?.rangeCount && excerpt.contains(selection.getRangeAt(0).commonAncestorContainer)) {
            selected = selection.toString().trim();
            button.hidden = !selected;
        }
    });
    button.addEventListener('click', () => {
        passage.value = selected;
        passage.focus();
        button.hidden = true;
    });
}
