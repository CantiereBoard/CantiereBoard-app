#!/bin/bash
# Prepara Redmine per CantiereBoard. Si lancia dalla cartella docker/redmine,
# dopo `docker compose up -d`; rilanciarlo non rompe niente, e rimette a posto
# quello che un giro interrotto ha lasciato a metà.
#
# Fa quello che altrimenti si farebbe a mano dall'amministrazione di Redmine:
#  - carica i dati predefiniti in italiano (tracker, stati, ruoli, priorità);
#  - accende l'API REST, che è spenta di serie;
#  - crea il progetto «cantiereboard», privato, con tutti i tracker;
#  - crea l'utente di servizio con cui CantiereBoard scrive i ticket, con un
#    ruolo suo che sa solo aprire e leggere ticket, e ne stampa la chiave da
#    mettere in src/.env di CantiereBoard;
#  - toglie ad «admin» la password di serie, se c'è ancora, e chiude la
#    registrazione libera.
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
    # grep senza -q, che legge fino in fondo: con -q esce alla prima riga,
    # `logs` muore di SIGPIPE e con pipefail la pipeline risulta fallita. Al
    # primo avvio i log sono corti e non si vede; rilanciando lo script su un
    # Redmine che gira da settimane si aspettavano dieci minuti a vuoto.
    if docker compose logs redmine 2>/dev/null | grep "Listening on" >/dev/null; then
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
# Di serie chiunque arrivi sul dominio può chiedere un account: qui gli utenti
# li crea chi amministra.
Setting.self_registration = "0"

# admin/admin è la password con cui Redmine nasce, ed è pubblicata da quando il
# proxy punta al dominio: fino al primo accesso chiunque la provi entra da
# amministratore, legge ogni segnalazione e rigenera la chiave del bot. Se è
# ancora quella, la si cambia qui con una casuale, da sostituire al primo
# accesso.
admin = User.find_by(login: "admin")
nuova_password_admin = nil
if admin&.check_password?("admin")
  nuova_password_admin = SecureRandom.hex(12)
  admin.password = admin.password_confirmation = nuova_password_admin
  admin.must_change_passwd = true
  admin.save!
end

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

# Un ruolo solo per il bot: aprire ticket (con gli allegati) e leggerli, note
# comprese. Non il primo ruolo che c'è, che con i dati predefiniti è Manager e
# sa anche cancellare ticket e gestire il progetto: se la chiave nel .env
# uscisse, darebbe solo quello che serve a CantiereBoard. Le note private non
# arrivano, perché il ruolo non ha view_private_notes.
ruolo = Role.find_by(name: "Servizio CantiereBoard") || Role.new(name: "Servizio CantiereBoard")
ruolo.permissions = %i[view_issues add_issues]
ruolo.issues_visibility = "all"
ruolo.assignable = false
ruolo.save!

membro = Member.find_by(project: progetto, user_id: bot.id) ||
  Member.new(project: progetto, principal: bot)
# Anche su un'installazione che c'è già: lì il bot aveva il ruolo Manager.
membro.role_ids = [ruolo.id]
membro.save!

puts ""
puts "Tracker (id: nome) — devono corrispondere a config/segnalazioni.php (1, 2, 3):"
Tracker.sorted.each { |t| puts "  #{t.id}: #{t.name}" }
puts ""
puts "Aggiungi a src/.env di CantiereBoard:"
puts "  REDMINE_URL=http://redmine:3000"
puts "  REDMINE_API_KEY=#{bot.api_key}"
puts "  REDMINE_PROGETTO=cantiereboard"
if nuova_password_admin
  puts ""
  puts "Password provvisoria di admin (va cambiata al primo accesso):"
  puts "  #{nuova_password_admin}"
end
FINE

rails_in_redmine redmine sh -c \
    'SECRET_KEY_BASE="$REDMINE_SECRET_KEY_BASE" exec bundle exec rails runner -e production "$1"' \
    configura "$RUBY"

echo
echo "==> Fatto."
