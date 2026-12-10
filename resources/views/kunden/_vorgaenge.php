<?php
/**
 * Reiter Vorgänge: die früher mit dem Kunden verknüpften Eventworx-Vorgänge
 * (Aufträge, Lieferscheine). Eventworx ist abgeschaltet – neu verknüpft wird
 * nichts mehr; die Liste bleibt zum Ansehen (Herkunft alter Prüfnachweise,
 * Vorschläge für alte Übergabeberichte) und zum Lösen mit „kunden.manage“.
 * Den Reiter gibt es nur, solange der Kunde solche Vorgänge hat
 * (KundenController::seite). Ohne Netz, ohne Links.
 *
 * @var array<string,mixed> $kunde
 * @var list<array<string,mixed>> $vorgaenge KundenService::vorgaenge()
 * @var bool $pflegen
 */
use App\Kunden\Pruefnachweise;
use App\Support\Csrf;
use App\Support\View;
use App\Support\Zeit;

$id = (int) $kunde['id'];
$arten = ['order' => 'Auftrag', 'offer' => 'Angebot', 'deliverynote' => 'Lieferschein'];
$tag = static fn (?string $iso): string => $iso === null ? '' : Zeit::anzeige($iso, 'd.m.Y');
$mietzeit = static fn (?string $von, ?string $bis): string => $von === null && $bis === null ? ''
    : ($von === $bis || $bis === null ? Pruefnachweise::datum($von) : Pruefnachweise::datum($von) . ' – ' . Pruefnachweise::datum($bis));
?>
<div class="card">
    <div class="card-head"><h2>Frühere Vorgänge aus Eventworx</h2><span class="hint">nur noch ansehen und lösen</span></div>
    <?php if ((string) ($kunde['ewx_kunde_ref'] ?? '') !== ''): ?>
        <p class="card-body small mb0">In Eventworx hieß der Kunde: <strong><?= View::e((string) $kunde['ewx_kunde_name'] !== '' ? (string) $kunde['ewx_kunde_name'] : 'Kunde ohne Namen') ?></strong></p>
    <?php endif; ?>
    <div class="table-wrap">
        <table class="tabelle-karten">
            <thead><tr><th>Vorgang</th><th>Titel</th><th>Mietzeit</th><th>Prüfnachweise</th><th>Verknüpft</th><th></th></tr></thead>
            <tbody>
            <?php if ($vorgaenge === []): ?>
                <tr><td colspan="6" class="muted">Keine früheren Vorgänge.</td></tr>
            <?php endif; ?>
            <?php foreach ($vorgaenge as $v): ?>
                <tr id="vorgang-<?= (int) $v['id'] ?>">
                    <td data-label="Vorgang"><strong><?= View::e(($arten[(string) $v['ewx_art']] ?? 'Vorgang') . ' ' . (string) $v['ewx_nummer']) ?></strong></td>
                    <td data-label="Titel"><?= View::e((string) $v['titel'] !== '' ? (string) $v['titel'] : '–') ?></td>
                    <td data-label="Mietzeit" class="small"><?= View::e($mietzeit($v['von'], $v['bis']) ?: '–') ?></td>
                    <td data-label="Prüfnachweise" class="small"><?= (int) $v['nachweise'] ?></td>
                    <td data-label="Verknüpft" class="small"><?= View::e($tag((string) $v['verknuepft_am'])) ?></td>
                    <td class="right">
                        <?php if ($pflegen): ?>
                            <form method="post" action="/kunden/<?= $id ?>/vorgang/<?= (int) $v['id'] ?>/loesen"
                                  data-confirm="Verknüpfung mit <?= View::e((string) $v['ewx_nummer']) ?> lösen? Prüfnachweise daraus bleiben beim Kunden.">
                                <?= Csrf::field() ?><button class="btn btn-sm btn-ghost" type="submit">Lösen</button></form>
                        <?php endif; ?>
                    </td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    </div>
</div>
<p class="help">Eventworx ist abgeschaltet; Aufträge und Kunden führt jetzt Rentalmanagement (Reiter „Stammdaten“: mit einer Firma verknüpfen).
    Die früheren Vorgänge bleiben, bis sie jemand löst: Prüfnachweise daraus nennen ihre Herkunft, und alte Übergabeberichte zu diesen
    Vorgängen erscheinen weiter als Vorschlag (Reiter „Protokolle“). Zugeordnet wird nie automatisch.</p>
