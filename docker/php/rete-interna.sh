#!/bin/bash
# Fa risolvere un dominio ospitato su QUESTO stesso server al container del
# reverse proxy, invece che al suo indirizzo pubblico.
#
# ## Il problema
#
# La propria istanza ntfy dietro il reverse proxy ha un nome che risolve
# all'IP pubblico della macchina. Un container che ci prova esce e non rientra
# — il NAT non fa il giro di ritorno — e la connessione muore in timeout,
# mentre lo stesso curl dalla shell dell'host funziona.
#
# ## Perché non basta puntare il nome al gateway dell'host
#
# Era il primo tentativo (`extra_hosts: <dominio>:host-gateway`) e risolve
# metà del problema: dai container la porta 80 dell'host risponde, la 443 no
# — il firewall la lascia passare solo dall'esterno. Le notifiche viaggiano in
# https, quindi restava lo stesso identico timeout di prima.
#
# ## La strada che funziona: non uscire affatto
#
# Il reverse proxy è già un container attaccato alla rete `buntcse` — è così
# che raggiunge bcse_web — e quindi ha un nome che il DNS di Docker risolve
# dall'interno. Puntando lì il dominio, la richiesta non lascia mai la rete:
# niente NAT, niente firewall, e nessun IP scritto a mano che si rompe al
# prossimo riavvio.
#
# Il nome nella richiesta non cambia, quindi **il certificato resta valido** e
# l'indirizzo salvato nelle impostazioni non va toccato.
#
# Serve su `app` (il pulsante di prova) e su `scheduler` (i promemoria veri):
# metterlo su uno solo dei due fa riuscire la prova e fallire le notifiche
# notturne.

dominio="${DOMINIO_INTERNO:-}"
proxy="${PROXY_INTERNO:-npm}"

# Non configurato: è il caso normale in sviluppo e per chi non ospita nulla
# sulla stessa macchina.
if [ -z "$dominio" ]; then
    exit 0
fi

ip="$(getent hosts "$proxy" 2>/dev/null | awk '{ print $1; exit }')"

if [ -z "$ip" ]; then
    echo "==> rete interna: il proxy '$proxy' non risolve — controlla che sia attaccato alla rete buntcse."
    echo "                  '$dominio' continuerà a passare dall'IP pubblico, cioè ad andare in timeout."
    exit 0
fi

# DOMINIO_INTERNO può elencarne più d'uno, separati da spazi.
for nome in $dominio; do
    # /etc/hosts è un bind mount di Docker: va riscritto sul posto, non
    # sostituito. E va prima ripulito della riga precedente, perché al
    # riavvio il proxy può trovarsi a un indirizzo diverso.
    ripulito="$(awk -v d="$nome" '{ tieni = 1; for (i = 2; i <= NF; i++) if ($i == d) tieni = 0 } tieni' /etc/hosts)"
    printf '%s\n%s\t%s\n' "$ripulito" "$ip" "$nome" > /etc/hosts

    echo "==> rete interna: $nome -> $ip (container '$proxy')"
done
