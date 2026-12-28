# Anlagegüter

Unter **[Buchhaltung > Anlagegüter](/accounting/fixed-assets)** verwalten Sie Anschaffungen, die über mehrere Jahre abgeschrieben werden. nuxbe erstellt den Abschreibungsplan, bucht die fälligen Abschreibungen und führt den Buchwert.

## Anlagegut anlegen

1. Klicken Sie auf **Neu**.
2. Optional: Wählen Sie den **Einkaufsauftrag** und die **Auftragsposition**. Lieferant, Name, Anschaffungskosten und Anschaffungsdatum werden übernommen, das Anlagekonto nur, wenn die Position auf ein Anlagekonto gebucht ist.
3. Füllen Sie die übrigen Felder aus und klicken Sie auf **Speichern**.

| Feld                                            | Bedeutung                                                                                                  |
| ----------------------------------------------- | ---------------------------------------------------------------------------------------------------------- |
| **Anlagekonto**                                 | Konto vom Typ Anlage, auf dem das Anlagegut steht                                                          |
| **Abschreibungskonto**                          | Aufwandskonto für die monatliche Abschreibung                                                              |
| **Angeschafft am**                              | Datum der Anschaffung                                                                                      |
| **Abschreibung ab**                             | Bleibt das Feld leer, beginnt die Abschreibung im Monat der Anschaffung. Es zählt immer der volle Monat.   |
| **Extern abgeschrieben bis**                    | Monate bis einschließlich dieses Monats bucht nuxbe nicht, sie mindern aber den Buchwert                   |
| **Restbuchwert bei Übernahme**                  | Optional. Buchwert am Ende des letzten extern abgeschriebenen Monats, siehe [unten](#anlagegut-übernehmen) |
| **Anschaffungskosten**                          | Nettobetrag                                                                                                |
| **Restwert**                                    | Betrag, der am Ende der Nutzungsdauer stehen bleibt                                                        |
| **Nutzungsdauer in Monaten**                    | 1 bis 600 Monate                                                                                           |
| **Jahresabschreibung auf ganze Beträge runden** | Standardmäßig aus, siehe [unten](#auf-ganze-beträge-runden)                                                |

> **Hinweis:** Beginnt die Abschreibung vor dem laufenden Kalenderjahr, ist **Extern abgeschrieben bis** Pflicht. So bucht nuxbe nicht unbemerkt in abgeschlossene Jahre.

## Abschreibungsplan

nuxbe schreibt linear ab. Die Monatsrate wird auf den Cent abgerundet, der Rest kommt in den letzten Monat. Mit einem Restbuchwert bei Übernahme oder der jährlichen Rundung gelten andere Regeln, siehe unten. Der Tab **Abschreibungsplan** zeigt jeden Monat mit Betrag, Buchwert und Status:

- **Gebucht**: Die Abschreibung steht in den Buchungen.
- **Extern abgeschrieben**: Der Monat liegt vor der Übernahme in nuxbe.
- **Fällig**: Der Monat ist abgelaufen, aber noch nicht gebucht.
- **Offen**: Der Monat liegt in der Zukunft.
- **Abgegangen**: Der Monat liegt nach dem Abgang und wird nicht mehr gebucht.

## Anlagegut übernehmen

Wurde ein Anlagegut vorher in einer anderen Buchhaltung abgeschrieben, tragen Sie **Extern abgeschrieben bis** und den **Restbuchwert bei Übernahme** von dort ein. Der Abschreibungsplan beginnt dann im Folgemonat mit genau diesem Wert.

- Die ursprüngliche Monatsrate läuft weiter, kaufmännisch auf den Cent gerundet. Der letzte Monat gleicht die Differenz aus.
- Weicht der Wert um eine Monatsrate oder mehr vom Plan ab, zum Beispiel nach einer Sonderabschreibung, wird er gleichmäßig auf die restlichen Monate verteilt.
- Ohne Restbuchwert bei Übernahme berechnet nuxbe den Buchwert aus Anschaffungskosten und Nutzungsdauer.

Beispiel: 6.000,00 auf 36 Monate ergeben 166,67 im Monat. Mit einem Restbuchwert von 4.000,00 nach 12 Monaten bucht nuxbe 23 Monate lang 166,67 und im letzten Monat 166,59.

## Auf ganze Beträge runden

Manche Buchhaltungen schreiben pro Jahr ganze Beträge ab. Mit **Jahresabschreibung auf ganze Beträge runden** rechnet nuxbe für dieses Anlagegut genauso. Der Abschreibungssatz wird auf zwei Nachkommastellen gerundet, der Jahresbetrag auf einen ganzen Betrag. Das erste Jahr nimmt zusätzlich die Cent der Anschaffungskosten auf.

> **Hinweis:** Verwenden Sie bei der Übernahme eines gerundeten Anlageguts den Buchwert am Jahresende. Innerhalb eines Jahres können einzelne Monate von der bisherigen Buchhaltung abweichen.

## Abschreibungen buchen

Am Ersten jedes Monats bucht nuxbe alle fälligen Abschreibungen, jeweils auf den Monatsletzten. Mit **Bis heute buchen** stoßen Sie das für ein einzelnes Anlagegut selbst an. Vor dem Buchen fragt nuxbe einmal nach.

> **Hinweis:** Kann auf eines der Konten nicht mehr gebucht werden, zum Beispiel weil sein Typ geändert wurde, überspringt der monatliche Lauf das Anlagegut. Seine Monate bleiben auf **Fällig**.

Sobald eine Abschreibung gebucht ist, lassen sich Beträge, Nutzungsdauer, Abschreibungsbeginn, Restbuchwert bei Übernahme, Rundung und Konten nicht mehr ändern.

## Einkaufsauftrag verknüpfen

Im Tab **Allgemein** steht der verknüpfte **Einkaufsauftrag**. Ein Klick auf die Beschriftung öffnet den Auftrag, sofern Sie Aufträge öffnen dürfen.

1. Klicken Sie auf **Bearbeiten**.
2. Wählen Sie einen Einkaufsauftrag desselben Mandanten oder leeren Sie das Feld.
3. Klicken Sie auf **Speichern**.

Das geht auch nach gebuchten Abschreibungen und nach dem Abgang. Beträge, Konten und Abschreibungen ändern sich dadurch nicht. Beim Wechsel des Auftrags entfällt die bisher verknüpfte Auftragsposition.

Umgekehrt zeigt der Auftrag seine Anlagegüter im Tab **Zugehörige Vorgänge**. In der Liste der Anlagegüter können Sie Auftragsnummer und Rechnungsnummer über die Spaltenauswahl unter **Auftrag** einblenden.

## Buchungen zurücknehmen

1. Klicken Sie auf **Buchungen zurücknehmen**.
2. Wählen Sie das Datum, ab dem die Abschreibungen zurückgenommen werden.
3. Klicken Sie auf **Zurücknehmen**.

Gebuchte Abschreibungen werden nicht gelöscht. nuxbe bucht für jede eine Gegenbuchung mit heutigem Datum, vergangene Monate bleiben unverändert. Die Monate stehen danach wieder auf **Fällig** und werden beim nächsten Lauf erneut gebucht, wenn Sie das Anlagegut vorher nicht ändern. Die neuen Buchungen tragen das Datum des Laufs, nicht den alten Monatsletzten. So bleibt auch ein abgeschlossenes Jahr unverändert.

## Abgang buchen

Wird ein Anlagegut verkauft, verschrottet oder entnommen, klicken Sie auf **Abgang buchen** und geben das Datum und das Abgangskonto an. nuxbe bucht die Abschreibung bis einschließlich des Abgangsmonats und den restlichen Buchwert auf das Abgangskonto.

Mit **Abgang zurücknehmen** heben Gegenbuchungen den Restbuchwert und die Abschreibung des Abgangsmonats auf, wenn diese vor dem Monatsende gebucht wurde. Der Abschreibungsplan läuft danach weiter. Was bis zum Tag der Rücknahme fällig war, wird mit dem Datum des Laufs gebucht. Dasselbe gilt für einen neuen Abgang, dessen Datum nicht nach der Rücknahme liegt: Er wird mit dem Tag der Erfassung gebucht.
