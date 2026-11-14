#!/bin/bash
# Prepara Redmine per CantiereBoard. Si lancia dalla cartella docker/redmine,
# dopo `docker compose up -d`; rilanciarlo non rompe niente, e rimette a posto
# quello che un giro interrotto ha lasciato a metà.
#
# Fa quello che altrimenti si farebbe a mano dall'amministrazione di Redmine:
#  - carica i dati predefiniti in italiano (tracker, stati, ruoli, priorità);
#  - accende l'API REST, che è spenta di serie;
#  - crea il progetto «cantiereboard», privato, con tutti i tracker;
#  - crea l'utente di servizio con cui CantiereBoard scrive i ticket, e ne
#    stampa la chiave da mettere in src/.env di CantiereBoard.
set -euo pipefail

# Un comando Rails dentro il container.
#
# Due cose che non si vedono finché non si rompono:
#  - `exec` non passa dall'entrypoint dell'immagine, che è quello che dà a
#    Rails la chiave segreta: senza, ogni comando muore con «Missing
#    secret_key_base». La si passa qui, presa dall'ambiente del container.
#  - il codice Ruby viaggia come ARGOMENTO e non sullo standard input: con
#    `exec -T` lo stdin arriva o non arriva a seconda della versione di
#    Docker, e quando non arriva il runner riceve una stringa vuota.
rails_in_redmine() {
    docker compose exec -T "$@"
}

echo "==> Attendo che Redmine abbia finito di preparare il database"
# Al primo avvio il container applica le migrazioni e solo dopo accende il
# server: lanciare i comandi prima vuol dire trovarle a metà («undefined method
# description for IssueStatus»). Il server acceso è il segno che hanno finito.
for i in $(seq 1 120); do
    if docker compose logs redmine 2>/dev/null | grep -q "Listening on"; then
        break
    fi
    if [ "$i" -eq 120 ]; then
        echo "    Redmine non è partito in 10 minuti: guarda 'docker compose logs redmine'." >&2
        exit 1
    fi
    sleep 5
done

echo "==> Dati predefiniti (in italiano)"
# Se ci sono già, Redmine rifiuta di ricaricarli e lo dice: non è un errore.
rails_in_redmine -e REDMINE_LANG=it redmine sh -c \
    'SECRET_KEY_BASE="$REDMINE_SECRET_KEY_BASE" bundle exec rake redmine:load_default_data RAILS_ENV=production' \
    || echo "    (già caricati)"

echo "==> Progetto, API e utente di servizio"
read -r -d '' RUBY <<'FINE' || true
if Tracker.none? || Role.givable.none?
  abort "Mancano i dati predefiniti (tracker e ruoli): guarda l'errore qui sopra e rilancia lo script."
end

Setting.rest_api_enabled = "1"
Setting.default_language = "it"
Setting.text_formatting = "common_mark"
Setting.login_required = "1"

progetto = Project.find_by(identifier: "cantiereboard") || Project.new(
  name: "CantiereBoard", identifier: "cantiereboard", is_public: false)
# Anche su un progetto che c'è già: un giro interrotto può averlo creato prima
# che esistessero i tracker, e un progetto senza tracker non accetta ticket.
progetto.enabled_module_names = (progetto.enabled_module_names | %w[issue_tracking])
progetto.tracker_ids = Tracker.pluck(:id)
progetto.save!

bot = User.find_by(login: "cantiereboard") || User.new(
  login: "cantiereboard", firstname: "CantiereBoard", lastname: "Segnalazioni",
  mail: "segnalazioni@cantiereboard.invalid", language: "it")
bot.password = SecureRandom.hex(24) if bot.new_record?
bot.mail_notification = "none"
bot.save!

ruolo = Role.givable.sorted.first
unless Member.exists?(project: progetto, user: bot)
  Member.create!(project: progetto, principal: bot, role_ids: [ruolo.id])
end

puts ""
puts "Tracker (id: nome) — devono corrispondere a config/segnalazioni.php (1, 2, 3):"
Tracker.sorted.each { |t| puts "  #{t.id}: #{t.name}" }
puts ""
puts "Aggiungi a src/.env di CantiereBoard:"
puts "  REDMINE_URL=http://redmine:3000"
puts "  REDMINE_API_KEY=#{bot.api_key}"
puts "  REDMINE_PROGETTO=cantiereboard"
FINE

rails_in_redmine redmine sh -c \
    'SECRET_KEY_BASE="$REDMINE_SECRET_KEY_BASE" exec bundle exec rails runner -e production "$1"' \
    configura "$RUBY"

echo
echo "==> Fatto. Accedi a Redmine come admin/admin e cambia subito la password."
