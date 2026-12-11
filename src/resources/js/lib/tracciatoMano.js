/**
 * Il tracciato SVG di un tratto a mano, sulle tavole e sulle foto.
 *
 * La curva **passa per i punti**: è una Catmull-Rom centripeta, scritta come
 * cubiche. Prima passava per i punti di mezzo fra un campione e il successivo,
 * col campione come punto di controllo di una quadratica; andava bene finché i
 * campioni erano fitti, cioè mentre si scriveva. Ma a fine tratto i punti si
 * sfoltiscono (Ramer-Douglas-Peucker), e quelli che restano sono proprio i
 * vertici: una curva che non ci passa taglia ogni curva stretta e ogni
 * spigolo. Il gancio in alto di un «2» si schiacciava, l'angolo di un «7» si
 * arrotondava di sette pixel su trenta — la scrittura cambiava forma nel
 * momento in cui si alzava la penna.
 *
 * Centripeta e non uniforme: con punti a distanze molto diverse, come quelli
 * che lascia la semplificazione, l'uniforme fa pance e riccioli.
 *
 * **Negli spigoli la curva si spezza.** Dove il tratto gira di più di
 * sessanta gradi da un punto all'altro la mano ha fatto un angolo, e una curva
 * che arriva e riparte con la stessa direzione lo smusserebbe con un ricciolo
 * (quasi due pixel su una «L» alta trenta). Spezzare anche dove non serviva
 * costa poco: lì il tratto diventa la spezzata dei punti tenuti, che per
 * costruzione sta entro il mezzo pixel della semplificazione. Un arco ben
 * scritto, comunque, gira molto meno da un punto all'altro.
 *
 * Un campione solo resta un tondo: `M` e `L` sullo stesso punto, che con
 * l'estremità tonda il browser disegna come un punto. È il tocco secco con cui
 * si indica una cosa.
 *
 * `n` arrotonda i numeri che finiscono nella stringa: le foto ne tengono due
 * decimali, le tavole li lasciano come sono. Il disegno è lo stesso di
 * `App\Services\AppuntiFotoSvg::tratto()`, che lo mette nell'archivio: chi
 * cambia uno cambia l'altro.
 */
export function tracciato(p, n = (v) => v) {
    const quanti = p ? p.length >> 1 : 0;

    if (quanti < 1) return '';
    if (quanti === 1) return `M${n(p[0])} ${n(p[1])}L${n(p[0])} ${n(p[1])}`;

    const x = (i) => p[2 * i];
    const y = (i) => p[2 * i + 1];
    // La radice della distanza: è quello che fa «centripeta» la curva.
    const passo = (i, j) => Math.sqrt(Math.hypot(x(j) - x(i), y(j) - y(i)));
    const liscio = (i) => i > 0 && i < quanti - 1 && !spigolo(p, i);

    let d = `M${n(x(0))} ${n(y(0))}`;

    for (let i = 0; i < quanti - 1; i++) {
        const j = i + 1;
        const d2 = passo(i, j);
        // Un capo che non è liscio ha il punto di controllo su di sé: la curva
        // ne parte, o ci arriva, senza portarsi dietro la direzione di prima.
        let c1x = x(i);
        let c1y = y(i);
        let c2x = x(j);
        let c2y = y(j);

        if (d2 > 0 && liscio(i)) {
            const d1 = passo(i - 1, i);

            if (d1 > 0) {
                const k = 3 * d1 * (d1 + d2);
                const a = 2 * d1 * d1 + 3 * d1 * d2 + d2 * d2;

                c1x = (d1 * d1 * x(j) - d2 * d2 * x(i - 1) + a * x(i)) / k;
                c1y = (d1 * d1 * y(j) - d2 * d2 * y(i - 1) + a * y(i)) / k;
            }
        }

        if (d2 > 0 && liscio(j)) {
            const d3 = passo(j, j + 1);

            if (d3 > 0) {
                const k = 3 * d3 * (d3 + d2);
                const a = 2 * d3 * d3 + 3 * d3 * d2 + d2 * d2;

                c2x = (d3 * d3 * x(i) - d2 * d2 * x(j + 1) + a * x(j)) / k;
                c2y = (d3 * d3 * y(i) - d2 * d2 * y(j + 1) + a * y(j)) / k;
            }
        }

        d += `C${n(c1x)} ${n(c1y)} ${n(c2x)} ${n(c2y)} ${n(x(j))} ${n(y(j))}`;
    }

    return d;
}

/** Il tratto gira qui di più di sessanta gradi? (Il coseno sotto 0,5.) */
function spigolo(p, i) {
    const ax = p[2 * i] - p[2 * i - 2];
    const ay = p[2 * i + 1] - p[2 * i - 1];
    const bx = p[2 * i + 2] - p[2 * i];
    const by = p[2 * i + 3] - p[2 * i + 1];
    const l = Math.hypot(ax, ay) * Math.hypot(bx, by);

    return l > 0 && (ax * bx + ay * by) / l < 0.5;
}
