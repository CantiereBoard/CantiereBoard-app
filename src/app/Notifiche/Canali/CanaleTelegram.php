<?php

namespace App\Notifiche\Canali;

use App\Models\User;
use App\Notifiche\Canale;
use App\Notifiche\Esito;
use App\Notifiche\Messaggio;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * Notifiche tramite un bot Telegram.
 *
 * ## Cosa serve all'utente
 *
 * 1. un **bot**, creato scrivendo a [@BotFather](https://t.me/BotFather): in
 *    cambio dà un token nella forma `123456789:AA...`;
 * 2. la **chat** dove scrivere. Telegram non permette a un bot di scrivere per
 *    primo a uno sconosciuto — è la sua difesa contro lo spam — quindi
 *    l'utente deve mandare `/start` al proprio bot, e solo dopo il bot può
 *    rispondergli. L'identificativo della chat si legge aprendo
 *    `https://api.telegram.org/bot<TOKEN>/getUpdates`, oppure chiedendolo a un
 *    bot come [@userinfobot](https://t.me/userinfobot). Per un gruppo è un
 *    numero negativo, e il bot va prima aggiunto al gruppo.
 *
 * Il passaggio 2 è la parte che fa sbagliare tutti, ed è il motivo per cui il
 * pulsante di prova qui non è un lusso: l'errore che Telegram restituisce
 * ("chat not found", "bot was blocked by the user") dice esattamente cosa
 * manca, e viene mostrato all'utente invece di finire nel log.
 *
 * ## Perché HTML e non Markdown
 *
 * `parse_mode: HTML` permette il titolo in grassetto e chiede una sola cosa in
 * cambio: passare il testo per `htmlspecialchars`. Il MarkdownV2 di Telegram
 * pretende invece l'escape di quindici caratteri diversi, e un nome di
 * lavorazione con un trattino o un punto — cioè quasi tutti — farebbe
 * fallire l'invio con un errore incomprensibile.
 */
class CanaleTelegram implements Canale
{
    private const TIMEOUT_SECONDI = 10;

    /** Limite di Telegram per un singolo messaggio. */
    private const LUNGHEZZA_MASSIMA = 4096;

    public function chiave(): string
    {
        return 'telegram';
    }

    public function nome(): string
    {
        return 'Telegram';
    }

    public function presentazione(): string
    {
        return 'Recapita le notifiche in una chat Telegram tramite un bot. Crea il bot con '
            .'@BotFather, mandagli /start dall\'account che deve ricevere i messaggi, poi '
            .'incolla qui il token e l\'identificativo della chat.';
    }

    public function campi(): array
    {
        return [
            [
                'chiave' => 'token',
                'etichetta' => 'Token del bot',
                'tipo' => 'segreto',
                'obbligatorio' => true,
                'aiuto' => 'Te lo dà @BotFather quando crei il bot.',
                'esempio' => '123456789:AAH...',
            ],
            [
                'chiave' => 'chat_id',
                'etichetta' => 'Identificativo della chat',
                'tipo' => 'testo',
                'obbligatorio' => true,
                'aiuto' => 'Manda /start al tuo bot, poi apri https://api.telegram.org/bot<TOKEN>/getUpdates '
                    .'e leggi message.chat.id — non message.from.id, e nemmeno il numero prima dei due punti '
                    .'del token: quelli sono il bot, e un bot non può scrivere a sé stesso. Per un gruppo è un '
                    .'numero negativo e il bot va prima aggiunto al gruppo.',
                'esempio' => '123456789',
            ],
        ];
    }

    public function valida(array $configurazione): array
    {
        $token = trim((string) ($configurazione['token'] ?? ''));
        $chat = trim((string) ($configurazione['chat_id'] ?? ''));
        $errori = [];

        // La forma del token è nota e stabile: controllarla qui risparmia
        // all'utente un invio fallito per un "copia" preso male.
        if (! preg_match('/^\d+:[\w-]{20,}$/', $token)) {
            $errori['configurazione.token'] = ['Il token del bot ha la forma 123456789:AA… — copialo per intero da @BotFather.'];
        }

        // Un identificativo è un numero (negativo per i gruppi) oppure una
        // @menzione per i canali pubblici.
        if (! preg_match('/^(-?\d+|@[\w]{5,})$/', $chat)) {
            $errori['configurazione.chat_id'] = ["L'identificativo della chat è un numero, negativo se è un gruppo, oppure @nomecanale."];
        }

        // L'errore più comune in assoluto: si copia il numero del bot — la parte
        // prima dei due punti del token — al posto di quello della propria
        // chat. Telegram lo rifiuta con "the bot can't send messages to the
        // bot", ma tanto vale non farglielo nemmeno salvare.
        if ($errori === [] && $chat === strtok($token, ':')) {
            $errori['configurazione.chat_id'] = [
                "Questo è l'identificativo del bot, non della tua chat con lui: un bot non può scrivere a sé stesso. "
                .'Manda /start al bot e leggi message.chat.id da getUpdates.',
            ];
        }

        if ($errori !== []) {
            throw ValidationException::withMessages($errori);
        }

        return ['token' => $token, 'chat_id' => $chat];
    }

    public function descrizione(array $configurazione): string
    {
        $chat = (string) ($configurazione['chat_id'] ?? '');
        $tipo = str_starts_with($chat, '-') ? 'gruppo' : (str_starts_with($chat, '@') ? 'canale' : 'chat');

        // Del token si mostra solo il numero del bot, che non è un segreto: è
        // la parte prima dei due punti, e serve a distinguere due bot diversi.
        $bot = strtok((string) ($configurazione['token'] ?? ''), ':');

        return "{$tipo} {$chat}".($bot ? " · bot {$bot}" : '');
    }

    public function invia(array $configurazione, Messaggio $messaggio, User $destinatario): Esito
    {
        $token = (string) ($configurazione['token'] ?? '');
        $chat = (string) ($configurazione['chat_id'] ?? '');

        if ($token === '' || $chat === '') {
            return Esito::errore('Token o identificativo della chat mancanti.');
        }

        try {
            $risposta = Http::timeout(self::TIMEOUT_SECONDI)
                ->asJson()
                ->post("https://api.telegram.org/bot{$token}/sendMessage", [
                    'chat_id' => $chat,
                    'text' => $this->corpo($messaggio),
                    'parse_mode' => 'HTML',
                ]);

            if ($risposta->successful() && $risposta->json('ok') === true) {
                return Esito::ok();
            }

            // Telegram spiega sempre cosa non va in `description`, ed è un
            // messaggio utile: "chat not found", "bot was blocked by the user",
            // "Unauthorized". Vale molto più di un codice HTTP.
            $motivo = $risposta->json('description') ?: "Telegram ha risposto HTTP {$risposta->status()}";

            Log::warning("[telegram] invio alla chat {$chat} rifiutato: {$motivo}");

            return Esito::errore($this->tradotto((string) $motivo));
        } catch (Throwable $e) {
            Log::warning("[telegram] invio alla chat {$chat} non riuscito: {$e->getMessage()}");

            return Esito::errore($e->getMessage());
        }
    }

    /** Titolo in grassetto, corpo, e il link su una riga sua. */
    private function corpo(Messaggio $messaggio): string
    {
        $righe = [
            '<b>'.$this->esc($messaggio->titolo).'</b>',
            $this->esc($messaggio->testo),
        ];

        if ($messaggio->link !== null && $messaggio->link !== '') {
            $righe[] = $this->esc($messaggio->link);
        }

        $testo = implode("\n", array_filter($righe));

        return mb_strlen($testo) > self::LUNGHEZZA_MASSIMA
            ? mb_substr($testo, 0, self::LUNGHEZZA_MASSIMA - 1).'…'
            : $testo;
    }

    private function esc(string $testo): string
    {
        return htmlspecialchars($testo, ENT_NOQUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }

    /**
     * I due errori che capitano davvero valgono una spiegazione in italiano:
     * dicono all'utente cosa fare, non solo cosa è andato storto.
     */
    private function tradotto(string $motivo): string
    {
        return match (true) {
            str_contains($motivo, 'chat not found') => "Chat non trovata: manda /start al bot dall'account che deve ricevere le notifiche, poi ricontrolla l'identificativo.",
            str_contains($motivo, 'messages to the bot'),
            str_contains($motivo, 'messages to bots') => "L'identificativo è quello del bot stesso, e un bot non può scrivere a sé stesso: serve quello della tua chat con lui, cioè message.chat.id in getUpdates.",
            str_contains($motivo, 'Unauthorized') => 'Token del bot non valido: ricopialo da @BotFather.',
            str_contains($motivo, 'blocked by the user') => 'Il bot è stato bloccato: sbloccalo da Telegram e riprova.',
            default => $motivo,
        };
    }
}
