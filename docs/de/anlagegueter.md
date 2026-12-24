# Anlagegüter

Unter **[Buchhaltung > Anlagegüter](/accounting/fixed-assets)** verwalten Sie Anschaffungen, die über mehrere Jahre abgeschrieben werden. nuxbe erstellt den Abschreibungsplan, bucht die fälligen Abschreibungen und führt den Buchwert.

## Anlagegut anlegen

1. Klicken Sie auf **Neu**.
2. Optional: Wählen Sie den **Einkaufsauftrag** und die **Auftragsposition**. Lieferant, Name, Anschaffungskosten und Anschaffungsdatum werden übernommen, das Anlagekonto nur, wenn die Position auf ein Anlagekonto gebucht ist.
3. Füllen Sie die übrigen Felder aus und klicken Sie auf **Speichern**.

| Feld                         | Bedeutung                                                                                                |
| ---------------------------- | -------------------------------------------------------------------------------------------------------- |
| **Anlagekonto**              | Konto vom Typ Anlage, auf dem das Anlagegut steht                                                        |
| **Abschreibungskonto**       | Aufwandskonto für die monatliche Abschreibung                                                            |
| **Angeschafft am**           | Datum der Anschaffung                                                                                    |
| **Abschreibung ab**          | Bleibt das Feld leer, beginnt die Abschreibung im Monat der Anschaffung. Es zählt immer der volle Monat. |
| **Extern abgeschrieben bis** | Monate bis einschließlich dieses Monats bucht nuxbe nicht, sie mindern aber den Buchwert                 |
| **Anschaffungskosten**       | Nettobetrag                                                                                              |
| **Restwert**                 | Betrag, der am Ende der Nutzungsdauer stehen bleibt                                                      |
| **Nutzungsdauer in Monaten** | 1 bis 600 Monate                                                                                         |

> **Hinweis:** Beginnt die Abschreibung vor dem laufenden Kalenderjahr, ist **Extern abgeschrieben bis** Pflicht. So bucht nuxbe nicht unbemerkt in abgeschlossene Jahre.

## Abschreibungsplan

nuxbe schreibt linear ab. Die Monatsrate wird auf den Cent abgerundet, der Rest kommt in den letzten Monat. Der Tab **Abschreibungsplan** zeigt jeden Monat mit Betrag, Buchwert und Status:

- **Gebucht**: Die Abschreibung steht in den Buchungen.
- **Extern abgeschrieben**: Der Monat liegt vor der Übernahme in nuxbe.
- **Fällig**: Der Monat ist abgelaufen, aber noch nicht gebucht.
- **Offen**: Der Monat liegt in der Zukunft.
- **Abgegangen**: Der Monat liegt nach dem Abgang und wird nicht mehr gebucht.

## Abschreibungen buchen

Am Ersten jedes Monats bucht nuxbe alle fälligen Abschreibungen, jeweils auf den Monatsletzten. Mit **Bis heute buchen** stoßen Sie das für ein einzelnes Anlagegut selbst an.

> **Hinweis:** Kann auf eines der Konten nicht mehr gebucht werden, zum Beispiel weil sein Typ geändert wurde, überspringt der monatliche Lauf das Anlagegut. Seine Monate bleiben auf **Fällig**.

Sobald eine Abschreibung gebucht ist, lassen sich Beträge, Nutzungsdauer, Abschreibungsbeginn und Konten nicht mehr ändern.

## Buchungen zurücknehmen

1. Klicken Sie auf **Buchungen zurücknehmen**.
2. Wählen Sie das Datum, ab dem die Abschreibungen zurückgenommen werden.
3. Klicken Sie auf **Zurücknehmen**.

Gebuchte Abschreibungen werden nicht gelöscht. nuxbe bucht für jede eine Gegenbuchung mit heutigem Datum, vergangene Monate bleiben unverändert. Die Monate stehen danach wieder auf **Fällig** und werden beim nächsten Lauf erneut gebucht, wenn Sie das Anlagegut vorher nicht ändern. Die neuen Buchungen tragen das Datum des Laufs, nicht den alten Monatsletzten. So bleibt auch ein abgeschlossenes Jahr unverändert.

## Abgang buchen

Wird ein Anlagegut verkauft, verschrottet oder entnommen, klicken Sie auf **Abgang buchen** und geben das Datum und das Abgangskonto an. nuxbe bucht die Abschreibung bis einschließlich des Abgangsmonats und den restlichen Buchwert auf das Abgangskonto.

Mit **Abgang zurücknehmen** heben Gegenbuchungen den Restbuchwert und die Abschreibung des Abgangsmonats auf, wenn diese vor dem Monatsende gebucht wurde. Der Abschreibungsplan läuft danach weiter. Was bis zum Tag der Rücknahme fällig war, wird mit dem Datum des Laufs gebucht. Dasselbe gilt für einen neuen Abgang, dessen Datum nicht nach der Rücknahme liegt: Er wird mit dem Tag der Erfassung gebucht.
