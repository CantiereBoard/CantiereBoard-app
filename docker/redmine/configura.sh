#!/bin/bash
# Prepara Redmine per CantiereBoard. Si lancia una volta, a container avviati,
# dalla cartella docker/redmine; rilanciarlo non rompe niente.
#
# Fa quello che altrimenti si farebbe a mano dall'amministrazione di Redmine:
#  - carica i dati predefiniti in italiano (tracker Bug/Feature/Support,
#    stati, ruoli, priorità);
#  - accende l'API REST, che è spenta di serie;
#  - crea il progetto «cantiereboard», privato;
#  - crea l'utente di servizio con cui CantiereBoard scrive i ticket, e ne
#    stampa la chiave da mettere nel .env di CantiereBoard.
set -euo pipefail

# I comandi lanciati con `exec` non passano dall'entrypoint dell'immagine, che
# è quello che dà a Rails la chiave segreta: senza, ogni comando muore con
# «Missing secret_key_base». La si passa qui, presa dall'ambiente del container.
rails() {
    docker compose exec -T "$@"
}

echo "==> Dati predefiniti (in italiano)"
rails -e REDMINE_LANG=it redmine sh -c 'SECRET_KEY_BASE="$REDMINE_SECRET_KEY_BASE" bundle exec rake redmine:load_default_data RAILS_ENV=production' || \
    echo "    (già caricati)"

echo "==> Progetto, API e utente di servizio"
rails redmine sh -c 'SECRET_KEY_BASE="$REDMINE_SECRET_KEY_BASE" bundle exec rails runner -e production "$(cat)"' <<'RUBY'
Setting.rest_api_enabled = "1"
Setting.default_language = "it"
Setting.text_formatting = "common_mark"
Setting.login_required = "1"

progetto = Project.find_by(identifier: "cantiereboard") || Project.create!(
  name: "CantiereBoard", identifier: "cantiereboard", is_public: false,
  enabled_module_names: %w[issue_tracking], tracker_ids: Tracker.pluck(:id))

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
puts "Tracker (id: nome) — devono corrispondere a config/segnalazioni.php:"
Tracker.sorted.each { |t| puts "  #{t.id}: #{t.name}" }
puts ""
puts "Aggiungi a src/.env di CantiereBoard:"
puts "  REDMINE_URL=http://redmine:3000"
puts "  REDMINE_API_KEY=#{bot.api_key}"
puts "  REDMINE_PROGETTO=cantiereboard"
RUBY
echo
echo "==> Fatto. Accedi a Redmine come admin/admin e cambia subito la password."
