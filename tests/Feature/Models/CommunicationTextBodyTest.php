<?php

use FluxErp\Models\Communication;

// The text body of a sent mail is the stripped html body. "Wald &amp; Wiesn" stayed in the plain text.
test('the text body taken from the html body reads the characters, not their entities', function (): void {
    $communication = Communication::query()->create([
        'communication_type_enum' => 'mail',
        'subject' => 'Deine Buchung',
        'html_body' => '<p>Hotel Wald &amp; Wiesn GmbH &amp; Co. KG</p><p>&quot;Zimmer&quot; f&uuml;r Euch</p>',
    ]);

    expect($communication->fresh()->text_body)->toBe('Hotel Wald & Wiesn GmbH & Co. KG"Zimmer" für Euch');
});

test('a given text body keeps its characters too', function (): void {
    $communication = Communication::query()->create([
        'communication_type_enum' => 'mail',
        'subject' => 'Deine Buchung',
        'text_body' => '<p>Tom &amp; Jerry</p>',
    ]);

    expect($communication->fresh()->text_body)->toBe('Tom & Jerry');
});
