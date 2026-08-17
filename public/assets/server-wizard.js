(() => {
    'use strict';

    const form = document.querySelector('[data-server-wizard]');
    if (!(form instanceof HTMLFormElement)) {
        return;
    }

    const steps = Array.from(form.querySelectorAll('[data-wizard-step]'));
    const progress = Array.from(document.querySelectorAll('[data-wizard-go]'));
    const previous = form.querySelector('[data-wizard-previous]');
    const next = form.querySelector('[data-wizard-next]');
    const submit = form.querySelector('[data-wizard-submit]');
    const roleGuidance = form.querySelector('[data-role-guidance]');
    let current = 0;

    form.classList.add('wizard-enhanced');

    const valueFor = (source) => {
        if (source instanceof HTMLSelectElement) {
            return source.selectedOptions[0]?.textContent?.trim() || 'Not set';
        }
        if (source instanceof HTMLInputElement && source.type === 'radio') {
            const checked = form.querySelector(`[name="${source.name}"]:checked`);
            return checked?.closest('label')?.querySelector('strong')?.textContent?.trim() || 'Not selected';
        }
        return source.value.trim() || 'Not set';
    };

    const updateReview = () => {
        form.querySelectorAll('[data-review-source]').forEach((source) => {
            if (!(source instanceof HTMLInputElement || source instanceof HTMLSelectElement)) {
                return;
            }
            const key = source.dataset.reviewSource;
            const target = form.querySelector(`[data-review-value="${key}"]`);
            if (target) {
                target.textContent = valueFor(source);
            }
        });
    };

    const updateRoleGuidance = () => {
        const role = form.querySelector('[name="deployment_role"]:checked')?.value;
        if (!roleGuidance) {
            return;
        }
        roleGuidance.textContent = role === 'node'
            ? 'Node: after preflight, select an existing verified Pelican Panel before creating the node.'
            : role === 'panel_node'
                ? 'Panel + Node: Panel is completed and verified before the local Wings node is connected.'
                : role === 'panel'
                    ? 'Panel: only Panel-relevant checks and actions are shown for the server.'
                    : 'Select a role to see the appropriate workflow.';
    };

    const validateCurrent = () => {
        const controls = steps[current].querySelectorAll('input, select, textarea');
        for (const control of controls) {
            if ((control instanceof HTMLInputElement || control instanceof HTMLSelectElement || control instanceof HTMLTextAreaElement) && !control.checkValidity()) {
                control.reportValidity();
                return false;
            }
        }
        return true;
    };

    const show = (index, focus = true) => {
        current = Math.max(0, Math.min(index, steps.length - 1));
        steps.forEach((step, stepIndex) => {
            step.hidden = stepIndex !== current;
        });
        progress.forEach((button, stepIndex) => {
            button.setAttribute('aria-current', stepIndex === current ? 'step' : 'false');
            button.classList.toggle('wizard-step-complete', stepIndex < current);
            button.disabled = stepIndex > current + 1;
        });
        if (previous) previous.hidden = current === 0;
        if (next) next.hidden = current === steps.length - 1;
        if (submit) submit.hidden = current !== steps.length - 1;
        updateReview();
        updateRoleGuidance();
        if (focus) {
            steps[current].querySelector('input, select, textarea, button')?.focus({preventScroll: true});
            document.querySelector('[data-wizard-progress]')?.scrollIntoView({behavior: 'smooth', block: 'nearest'});
        }
    };

    next?.addEventListener('click', () => {
        if (validateCurrent()) show(current + 1);
    });
    previous?.addEventListener('click', () => show(current - 1));
    progress.forEach((button, index) => button.addEventListener('click', () => {
        if (index <= current || (index === current + 1 && validateCurrent())) show(index);
    }));
    form.addEventListener('input', () => {
        updateReview();
        updateRoleGuidance();
    });
    form.addEventListener('change', () => {
        updateReview();
        updateRoleGuidance();
    });

    show(0, false);
})();
