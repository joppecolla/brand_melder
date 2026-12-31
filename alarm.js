// Toont een alarm op elke pagina en zet het ook in de titel van het tabblad.
(() => {
    const balk = document.getElementById('alarm-wrap');
    const titel = document.title;

    // Titel volgt de balk, zodat je het alarm ook ziet als je op een ander tabblad zit
    function zetTitel() {
        const alarm = balk.querySelector('.alarm-bar') !== null;
        document.title = alarm ? 'ALARM | ' + titel : titel;
    }
    new MutationObserver(zetTitel).observe(balk, { childList: true });
    zetTitel();

    if ('zelf' in balk.dataset) return;        // het dashboard vernieuwt de balk zelf

    let vorige = '';
    async function kijk() {
        try {
            const antwoord = await fetch('alarm.php', { cache: 'no-store' });
            if (!antwoord.ok) return;          // bij een storing blijft de balk zoals hij was
            const { alarm } = await antwoord.json();
            const tekst = alarm.join(', ');
            if (tekst === vorige) return;
            vorige = tekst;
            balk.replaceChildren();
            if (!tekst) return;

            const bar = document.createElement('div');
            bar.className = 'alarm-bar';
            bar.setAttribute('role', 'alert');
            const vet = document.createElement('strong');
            vet.textContent = 'Alarm bij: ' + tekst + '.';
            const link = document.createElement('a');
            link.href = 'dashBoard.php';
            link.textContent = 'Naar het dashboard';
            bar.append(vet, ' Controleer de ruimte. Zie je vuur of rook, ga naar buiten en bel 112. ', link);
            balk.append(bar);
        } catch (fout) {
            console.error('Alarm niet kunnen ophalen:', fout);
        }
    }
    kijk();
    setInterval(kijk, 10000);
})();
