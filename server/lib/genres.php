<?php
// Fremde Genre-Namen auf die feste Genre-Liste der App abbilden (Puzzler → Puzzle, englische Namen → deutsch).
// Gleiche Tabellen wie GENRES / GENRE_ALIASES in core/src/metadata.rs der App (Werkstatt c9539a4, 2026-11-29) –
// bei Änderungen dort hier nachziehen. Unbekanntes bleibt stehen (die Vorprüfung meldet es als Hinweis).
// Maps foreign genre names onto the app's fixed genre list; same tables as the app's metadata.rs.
declare(strict_types=1);

/** Feste Liste: deutsch => englisch. */
const BB_GENRES = [
    'Plattform' => 'Platform',
    'Jump \'n\' Run' => 'Run & Jump',
    'Shoot\'em Up' => 'Shoot\'em Up',
    'Horizontal' => 'Horizontal',
    'Vertikal' => 'Vertical',
    'Action' => 'Action',
    'Labyrinth' => 'Maze',
    'Abenteuer' => 'Adventure',
    'Breakout Spiele' => 'Breakout games',
    'Text' => 'Text',
    'Grafik' => 'Graphics',
    'Strategie' => 'Strategy',
    'Puzzle' => 'Puzzle',
    'Fallen' => 'Falling blocks',
    'Überlegung' => 'Thinking',
    'Rollenspiele' => 'Role-playing',
    'Rennen' => 'Racing',
    'Fahren' => 'Driving',
    'Simulation' => 'Simulation',
    'Sport' => 'Sports',
    'Shooter' => 'Shooter',
    'Beat\'em Up' => 'Beat\'em Up',
    'Kartenspiele' => 'Card games',
    'Brettspiele' => 'Board games',
    'Flipper' => 'Pinball',
    'Gelegenheitsspiel' => 'Casual',
    'Geschicklichkeit' => 'Skill',
    'Arcade' => 'Arcade',
    'Sammlung' => 'Compilation',
    'Lernspiel' => 'Educational',
    'Quiz' => 'Quiz',
    'Kampf' => 'Fighting',
    'Flug' => 'Flight',
    'Musik' => 'Music',
    'Verschiedenes' => 'Miscellaneous',
];

/** Fremde Namen (Kleinschreibung) => Genre der festen Liste (auch „Haupt / Unter“). */
const BB_GENRE_ALIASE = [
    'puzzler' => 'Puzzle',
    'puzzlespiel' => 'Puzzle',
    'puzzle game' => 'Puzzle',
    'puzzle-game' => 'Puzzle',
    'denkspiel' => 'Überlegung',
    'logik' => 'Überlegung',
    'logic' => 'Überlegung',
    'thinking' => 'Überlegung',
    'platformer' => 'Plattform',
    'plattformer' => 'Plattform',
    'jump\'n\'run' => 'Jump \'n\' Run',
    'jump and run' => 'Jump \'n\' Run',
    'jump & run' => 'Jump \'n\' Run',
    'jump \'n run' => 'Jump \'n\' Run',
    'shoot \'em up' => 'Shoot\'em Up',
    'shoot-em-up' => 'Shoot\'em Up',
    'shoot em up' => 'Shoot\'em Up',
    'shootemup' => 'Shoot\'em Up',
    'shmup' => 'Shoot\'em Up',
    'shump' => 'Shoot\'em Up',
    'beat \'em up' => 'Beat\'em Up',
    'beat-em-up' => 'Beat\'em Up',
    'beat em up' => 'Beat\'em Up',
    'adventure' => 'Abenteuer',
    'text adventure' => 'Abenteuer / Text',
    'textadventure' => 'Abenteuer / Text',
    'interactive fiction' => 'Abenteuer / Text',
    'grafikadventure' => 'Abenteuer / Grafik',
    'graphic adventure' => 'Abenteuer / Grafik',
    'point and click' => 'Abenteuer / Grafik',
    'rpg' => 'Rollenspiele',
    'rollenspiel' => 'Rollenspiele',
    'role playing' => 'Rollenspiele',
    'role-playing game' => 'Rollenspiele',
    'rennspiel' => 'Rennen',
    'race' => 'Rennen',
    'racer' => 'Rennen',
    'maze' => 'Labyrinth',
    'labyrinthspiel' => 'Labyrinth',
    'breakout' => 'Breakout Spiele',
    'strategy' => 'Strategie',
    'strategiespiel' => 'Strategie',
    'sports' => 'Sport',
    'sportspiel' => 'Sport',
    'pinball' => 'Flipper',
    'card game' => 'Kartenspiele',
    'kartenspiel' => 'Kartenspiele',
    'board game' => 'Brettspiele',
    'brettspiel' => 'Brettspiele',
    'educational' => 'Lernspiel',
    'edutainment' => 'Lernspiel',
    'lernen' => 'Lernspiel',
    'compilation' => 'Sammlung',
    'fighting' => 'Kampf',
    'fighter' => 'Kampf',
    'kampfspiel' => 'Kampf',
    'flight' => 'Flug',
    'flugsimulator' => 'Flug',
    'flight simulator' => 'Flug',
    'casual' => 'Gelegenheitsspiel',
    'skill' => 'Geschicklichkeit',
    'geschicklichkeitsspiel' => 'Geschicklichkeit',
    'music' => 'Musik',
    'misc' => 'Verschiedenes',
    'miscellaneous' => 'Verschiedenes',
    'sonstiges' => 'Verschiedenes',
    'falling blocks' => 'Fallen',
    'shooting' => 'Shooter',
    'ballerspiel' => 'Shooter',
];

function bb_genre_teil(string $g): string
{
    $g = trim($g);
    $low = mb_strtolower($g);
    foreach (BB_GENRES as $de => $en) {
        if (mb_strtolower($de) === $low || mb_strtolower($en) === $low) {
            return $de;
        }
    }
    return BB_GENRE_ALIASE[$low] ?? $g;
}

/** Liste von Genres („A“ oder „A / B“, auch „A, B“ in einem Eintrag) auf die feste Liste abbilden, Doppelte weglassen. */
function bb_genres_angleichen(array $genres): array
{
    $aus = [];
    foreach ($genres as $eintrag) {
        foreach (explode(',', (string)$eintrag) as $item) {
            $teile = [];
            foreach (explode('/', $item) as $t) {
                if (trim($t) === '') {
                    continue;
                }
                foreach (explode(' / ', bb_genre_teil($t)) as $p) {
                    if (!in_array($p, $teile, true)) {
                        $teile[] = $p;
                    }
                }
            }
            $g = implode(' / ', $teile);
            if ($g !== '' && !in_array($g, $aus, true)) {
                $aus[] = $g;
            }
        }
    }
    return $aus;
}
