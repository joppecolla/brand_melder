-- Database van de Brand-Melder (PostgreSQL / Neon).
-- Voer dit bestand één keer uit in de SQL Editor van Neon, vóór je de website start.
-- Het is veilig om het opnieuw uit te voeren: bestaande tabellen en gegevens blijven staan.

-- Algemene instellingen: altijd precies één rij (id = 1)
CREATE TABLE IF NOT EXISTS melder_status (
    id                  integer PRIMARY KEY,
    co2_alarm_threshold integer NOT NULL DEFAULT 1000,   -- ppm eCO2, instelbaar door de admin
    mq2_alarm_threshold real    NOT NULL DEFAULT 0.3,    -- volt, instelbaar door de admin
    verzend_interval    integer NOT NULL DEFAULT 120,    -- seconden tussen twee metingen naar de server
    -- laatste toestand die een melder doorgaf
    laatste_contact     timestamptz,
    apparaat_modus      text    NOT NULL DEFAULT 'online',
    alarm_actief        boolean NOT NULL DEFAULT false,
    alarm_gedempt       boolean NOT NULL DEFAULT false,
    alarm_reden         text    NOT NULL DEFAULT '',
    -- beginwaarden zolang een melder geen eigen rij in melder_bediening heeft
    muziek              boolean NOT NULL DEFAULT false,
    volume              integer NOT NULL DEFAULT 25,
    gekozen_liedje      integer NOT NULL DEFAULT 1
);
INSERT INTO melder_status (id) VALUES (1) ON CONFLICT (id) DO NOTHING;

-- Historiek van alle metingen
CREATE TABLE IF NOT EXISTS sensor_data (
    id               bigserial PRIMARY KEY,
    melder_id        text,
    temperatuur      real,                               -- graden Celsius
    luchtvochtigheid real,                               -- procent
    co2              integer,                            -- ppm eCO2
    mq2_raw          integer,                            -- ruwe ADC-waarde (0-4095)
    mq2_spanning     real,                               -- volt aan de uitgang van de MQ-2
    batterij         integer,                            -- niet gebruikt: de melder meet zijn batterijniveau niet
    alarm            boolean NOT NULL DEFAULT false,
    gedempt          boolean NOT NULL DEFAULT false,
    created_at       timestamptz NOT NULL DEFAULT now()
);

-- Logboek: alarmen, muziek en gewijzigde instellingen
CREATE TABLE IF NOT EXISTS meldingen (
    id         bigserial PRIMARY KEY,
    melder_id  text,
    tekst      text NOT NULL,
    niveau     text NOT NULL DEFAULT 'info',             -- alarm, ok of info
    created_at timestamptz NOT NULL DEFAULT now()
);

-- De tabellen gebruikers, login_pogingen, melder_koppel, melder_sleutel, melder_namen, melder_bediening
-- en melder_toestand maakt de website zelf aan bij het eerste gebruik.

-- Admin maken: registreer eerst een account op de website, voer daarna dit uit met jouw e-mailadres:
-- UPDATE gebruikers SET is_admin = true WHERE email = 'jij@voorbeeld.be';
