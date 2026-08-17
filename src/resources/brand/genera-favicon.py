"""Il favicon è l'unico caso in cui il logo va semplificato.

A 16 pixel le linee di quota e i muri della planimetria diventano tre pixel
grigi indistinguibili: restano la C arancione e il fondo, che è quanto serve
perché in una fila di schede si riconosca la nostra.
"""
import pathlib

FONDO = '#0F2231'
ARANCIO = '#F49800'

# La C nel disegno originale, tenendo conto dello spessore e delle punte tonde.
C = {'x': 45.5, 'y': 35.5, 'w': 39, 'h': 53}


def favicon(lato, quota=0.66, raggio=None):
    scala = (lato * quota) / C['h']
    dx = (lato - C['w'] * scala) / 2 - C['x'] * scala
    dy = (lato - C['h'] * scala) / 2 - C['y'] * scala
    r = f' rx="{raggio}"' if raggio else ''

    return (f'<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 {lato} {lato}" '
            f'width="{lato}" height="{lato}">\n'
            f'  <rect width="{lato}" height="{lato}"{r} fill="{FONDO}"/>\n'
            f'  <g transform="translate({dx:.2f} {dy:.2f}) scale({scala:.4f})">\n'
            f'    <path d="M 78 42 H 52 C 42 42 42 82 52 82 H 78" fill="none" '
            f'stroke="{ARANCIO}" stroke-width="13" stroke-linecap="round" '
            f'stroke-linejoin="round"/>\n  </g>\n</svg>\n')


pathlib.Path('/tmp/icone/favicon.svg').write_text(favicon(64, raggio=12))
print('favicon.svg rifatto')
