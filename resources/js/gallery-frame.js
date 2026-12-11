// Strona serwisu w ukrytej ramce (galeria mediów i kolejka publikacji na X): ten sam adres i to samo logowanie,
// szerokość komputera (układ jak na dużym ekranie), gotowa po wczytaniu i chwili na Livewire.

export const wait = (ms) => new Promise((resolve) => setTimeout(resolve, ms));

export const openFrame = (url) =>
    new Promise((resolve, reject) => {
        const frame = document.createElement('iframe');
        frame.setAttribute('aria-hidden', 'true');
        frame.tabIndex = -1;
        frame.style.cssText = 'position:fixed;left:-20000px;top:0;width:1280px;height:2400px;border:0;pointer-events:none';
        const timer = setTimeout(() => reject(new Error('timeout')), 30000);
        frame.addEventListener('load', async () => {
            clearTimeout(timer);
            await wait(2500);
            resolve(frame);
        });
        frame.src = url;
        document.body.appendChild(frame);
    });
