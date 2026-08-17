"""Genera il set di icone di CantiereBoard dall'isotipo del logo.

L'isotipo è ridisegnato qui dai suoi elementi (gli stessi del logo completo)
invece di essere riscalato da un PNG: a 192 pixel la differenza fra un vettore
e un raster ingrandito si vede tutta.
"""
import pathlib

# Il disegno originale vive in un'area 100x109 con origine (18,15).
CONTENUTO = {'x': 18, 'y': 15, 'w': 100, 'h': 109}

FONDO = '#0F2231'      # dalla scritta «Cantiere» del logo
MURA = '#E6EAED'       # chiari: su fondo scuro il grigio del logo sparirebbe
QUOTE = '#7C8994'      # le linee di quota restano un passo indietro
ARANCIO = '#F49800'

ISOTIPO = '''  <g stroke="{quote}" stroke-width="1.5" stroke-dasharray="4,3" fill="none">
    <line x1="72" y1="12" x2="105" y2="12"/>
    <line x1="48" y1="5" x2="48" y2="30"/>
    <line x1="12" y1="20" x2="12" y2="92"/>
    <line x1="8" y1="62" x2="48" y2="62"/>
    <line x1="108" y1="22" x2="108" y2="102"/>
    <line x1="24" y1="108" x2="88" y2="108"/>
    <line x1="62" y1="88" x2="62" y2="114"/>
  </g>
  <g fill="{mura}">
    <rect x="22" y="22" width="5" height="26" rx="1"/>
    <rect x="22" y="22" width="26" height="5" rx="1"/>
    <circle cx="48" cy="24.5" r="3.5"/>
    <rect x="60" y="22" width="28" height="5" rx="1"/>
    <rect x="83" y="22" width="5" height="12" rx="1"/>
    <rect x="58" y="26" width="5" height="5" rx="1"/>
    <rect x="76" y="44" width="10" height="5" rx="1"/>
    <rect x="81" y="40" width="5" height="12" rx="1"/>
    <rect x="93" y="44" width="5" height="32" rx="1"/>
    <rect x="78" y="72" width="20" height="5" rx="1"/>
    <rect x="22" y="92" width="22" height="5" rx="1"/>
    <rect x="50" y="92" width="30" height="5" rx="1"/>
    <rect x="62" y="83" width="5" height="14" rx="1"/>
    <rect x="22" y="70" width="5" height="27" rx="1"/>
    <rect x="22" y="56" width="5" height="10" rx="1"/>
    <rect x="18" y="58" width="10" height="5" rx="1"/>
  </g>
  <path d="M 78 42 H 52 C 42 42 42 82 52 82 H 78" fill="none" stroke="{arancio}"
        stroke-width="13" stroke-linecap="round" stroke-linejoin="round"/>'''


def icona(lato, quota, raggio=None, fondo=FONDO, mura=MURA, quote=QUOTE):
    """
    `quota` è la frazione del lato occupata dal disegno.

    Per le maskable si sta larghi: Android ritaglia a cerchio, e un cerchio
    inscritto nell'80% del quadrato contiene un quadrato di lato 0.566 — oltre
    quello gli angoli vengono tagliati.
    """
    scala = (lato * quota) / max(CONTENUTO['w'], CONTENUTO['h'])
    largo = CONTENUTO['w'] * scala
    alto = CONTENUTO['h'] * scala
    dx = (lato - largo) / 2 - CONTENUTO['x'] * scala
    dy = (lato - alto) / 2 - CONTENUTO['y'] * scala

    sfondo = (f'<rect width="{lato}" height="{lato}" rx="{raggio}" fill="{fondo}"/>'
              if raggio else f'<rect width="{lato}" height="{lato}" fill="{fondo}"/>')

    return (f'<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 {lato} {lato}" '
            f'width="{lato}" height="{lato}">\n  {sfondo}\n'
            f'  <g transform="translate({dx:.2f} {dy:.2f}) scale({scala:.4f})">\n'
            + ISOTIPO.format(mura=mura, quote=quote, arancio=ARANCIO)
            + '\n  </g>\n</svg>\n')


cartella = pathlib.Path('/tmp/icone')

# Icone normali: nessuna maschera, il disegno può respirare fino al 78%.
for lato in (192, 512):
    (cartella / f'icon-{lato}.svg').write_text(icona(lato, 0.78))

# Maskable: 55% del lato, che sta dentro il cerchio di sicurezza senza perdere
# un angolo. Meglio un filo più piccola che decapitata.
for lato in (192, 512):
    (cartella / f'icon-{lato}-maskable.svg').write_text(icona(lato, 0.55))

# iOS non maschera, arrotonda: il disegno può stare al 72%.
(cartella / 'apple-touch-icon.svg').write_text(icona(180, 0.72))

# Favicon: a 16 pixel conta solo che si riconosca la C arancione.
(cartella / 'favicon.svg').write_text(icona(64, 0.82, raggio=10))

print('\n'.join(sorted(p.name for p in cartella.glob('*.svg'))))
