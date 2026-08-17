(() => {
    'use strict';

    const clock = document.querySelector('[data-oslo-clock]');
    if (!clock) {
        return;
    }

    const currentYear = document.querySelector('[data-current-year]');
    const formatter = new Intl.DateTimeFormat('en-GB', {
        timeZone: 'Europe/Oslo',
        hour: '2-digit',
        minute: '2-digit',
        second: '2-digit',
        day: '2-digit',
        month: '2-digit',
        year: 'numeric',
        hourCycle: 'h23',
    });

    const update = () => {
        const now = new Date();
        const values = {};

        for (const part of formatter.formatToParts(now)) {
            if (part.type !== 'literal') {
                values[part.type] = part.value;
            }
        }

        clock.textContent = `${values.hour}:${values.minute}:${values.second} ${values.day}/${values.month}/${values.year}`;
        clock.dateTime = now.toISOString();

        if (currentYear) {
            currentYear.textContent = values.year;
        }
    };

    update();
    window.setInterval(update, 1000);
})();
