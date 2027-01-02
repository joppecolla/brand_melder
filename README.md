<img src="logo.svg" width="90" alt="Logo van J&J Brandmelders">

# Brand-Melder van J&J Brandmelders

Een zelfgebouwde slimme rookmelder met een ESP32-S3. Hij meet rook, gas, temperatuur, luchtvochtigheid en luchtkwaliteit, slaat ter plaatse alarm met muziek en stuurt zijn metingen naar een website. Daar volg je alles op afstand en krijg je een mail als een alarm blijft afgaan.

Website: https://brand-melder.onrender.com

![De melder](melder.jpg)

> Dit is een schoolproject voor het vak IoT Technologie. Het is een prototype en vervangt geen gekeurde rookmelder.

## Inhoud

1. [Probleem en doelgroep](#probleem-en-doelgroep)
2. [Werking](#werking)
3. [Blokschema](#blokschema)
4. [Waarom deze technologie](#waarom-deze-technologie)
5. [Hardware en aansluitschema](#hardware-en-aansluitschema)
6. [Installatie](#installatie)
7. [Website](#website)
8. [API en database](#api-en-database)
9. [Uitbreidingen](#uitbreidingen)
10. [Beperkingen](#beperkingen)

## Probleem en doelgroep

Een gewone rookmelder piept alleen in de kamer waar hij hangt. Ben je niet thuis, dan weet je van niets. Je ziet ook niet wat hij meet of of hij nog werkt.

De Brand-Melder is bedoeld voor studenten op kot, mensen in een appartement en iedereen die de metingen van zijn woning online wil volgen. Je kunt meerdere melders aan één account koppelen, bijvoorbeeld één op kot en één thuis.

## Werking

De ESP32 beslist zelf of er alarm is. Hij heeft daar geen wifi of server voor nodig.

| Meting | Alarm vanaf | Alarm stopt onder | Instelbaar |
|---|---|---|---|
| Rook en gas (MQ-2) | 0,3 V | grens min 0,2 V | door de admin |
| Luchtkwaliteit (eCO₂) | 1000 ppm | grens min 50 ppm | door de admin |
| Temperatuur | 35 °C | 34 °C | nee |

De alarmgrens ligt telkens hoger dan de waarde waarop het alarm stopt. Zo gaat het alarm niet voortdurend aan en uit rond de grens.

**De MQ-2 geeft in schone lucht bijna 0 V.** Dat is normaal bij onze opstelling. Bij rook stijgt de spanning. Daarom ligt de grens op 0,3 V. De melder meet rook elke seconde en geeft alarm na drie metingen na elkaar boven de grens, zodat één piek geen vals alarm geeft. De sensor moet na het opstarten 3 minuten opwarmen en geeft in die tijd geen alarm. De CO₂-sensor (ENS160) warmt ook 3 minuten op en geeft dan evenmin alarm, want hij kan in die tijd te hoge waarden meten. Het temperatuuralarm werkt wel meteen.

### Wat gebeurt er bij een alarm?

1. De melder speelt meteen luid ons eigen alarmlied en de rode LED's gaan aan. Het lied herhaalt tot het alarm stopt.
2. Je hebt 60 seconden om het alarm met knop 1 te stoppen, bijvoorbeeld bij aangebrand eten.
3. Stopt niemand het alarm, dan verschijnt het op het dashboard en krijgt iedereen die de melder gekoppeld heeft een mail.

### Knoppen

| Knop | Functie |
|---|---|
| Knop 1 | Stopt het alarm vijf minuten lang en stopt de muziek, ook op de website. Komt er intussen een ander gevaar bij, dan gaat het alarm toch opnieuw af |
| Knop 2 | Speelt een willekeurig liedje, ook zichtbaar op de website (niet tijdens een alarm) |
| Knop 1 + 2 | Zet de wifi aan of uit; de melder blijft meten en alarm geven, maar stuurt bewust geen mails, ook niet achteraf |

### LED's

| LED | Betekenis |
|---|---|
| Blauw | De melder werkt |
| Groen | Verbonden met wifi |
| 3 x rood | Alarm (blauw en groen gaan dan uit) |

## Blokschema

```mermaid
flowchart LR
    subgraph melder["Melder (ESP32-S3)"]
        mq2["MQ-2<br/>rook en gas"] --> esp["ESP32-S3<br/>meet, beslist, bewaart instellingen"]
        ens["ENS160 + AHT20<br/>eCO₂, temperatuur, vocht"] --> esp
        dht["DHT20<br/>temperatuur, vocht"] --> esp
        knop["Knoppen"] --> esp
        esp --> mp3["DFPlayer + luidspreker"]
        esp --> led["LED's"]
    end
    esp <-- "HTTPS + JSON<br/>heen: metingen en alarm<br/>terug: instellingen en muziek" --> api["api.php<br/>op Render"]
    api <--> db[("PostgreSQL<br/>op Neon")]
    api -- "alarm" --> mail["Mail via Brevo"]
    db <--> web["Dashboard en admin"]
    gebruiker(["Gebruiker"]) <--> web
    mail --> gebruiker
```

Elke melder heeft een eigen ID en gebruikt dezelfde server. Wij gebruiken er twee.

Zo vaak stuurt een melder gegevens:

- **Meting:** standaard elke 2 minuten het gemiddelde van vier metingen. De admin kan dit instellen van 10 seconden tot 1 uur.
- **Statusbericht:** na 15 seconden zonder contact, zodat de melder ook de nieuwste instellingen ophaalt.
- **Alarm:** zodra het 60 seconden duurt, en opnieuw als het voorbij is.

## Waarom deze technologie

| Keuze | Reden |
|---|---|
| **ESP32-S3** | Wifi ingebouwd, genoeg pinnen voor twee I²C-bussen, een analoge ingang en een seriële poort, en veel goedkoper en zuiniger dan een Raspberry Pi |
| **HTTPS met JSON** in plaats van MQTT | Een melder stuurt maar om de paar seconden iets kleins. HTTPS werkt op bijna elk netwerk, is versleuteld en heeft geen aparte broker nodig. Het antwoord van de server gebruiken we om instellingen terug te sturen |
| **MQ-2** | Reageert op rook en brandbare gassen, wat de andere sensoren niet rechtstreeks meten |
| **Twee temperatuursensoren** | We gebruiken het gemiddelde. Valt er één uit, dan werkt de andere verder |
| **DFPlayer Mini** | Speelt mp3's van een SD-kaart zonder de ESP te belasten |
| **PostgreSQL op Neon** | Metingen zijn tabellen met een tijdstip; daar is SQL sterk in. Neon draait online, dus wij beheren geen eigen server |
| **PHP in Docker op Render** | Een nieuwe versie op GitHub komt automatisch online, met HTTPS inbegrepen |

## Hardware en aansluitschema

![Aansluitschema](docs/aansluitschema.svg)

| Onderdeel | Aansluiting | Pin op de ESP32-S3 |
|---|---|---|
| ENS160 + AHT20 | SDA / SCL / INT | GPIO 10 / GPIO 11 / GPIO 7 |
| DHT20 | SDA / SCL | GPIO 8 / GPIO 9 |
| MQ-2 | AO via spanningsdeler 2 x 10 kΩ | GPIO 6 |
| DFPlayer Mini | TX / RX (via R1) | GPIO 18 / GPIO 17 |
| Blauwe LED | via R2 | GPIO 4 |
| Groene LED | via R3 | GPIO 5 |
| 3 rode LED's | elk via een eigen weerstand (R4, R5, R6) | GPIO 12 |
| Knop 1 | naar GND, interne pull-up | GPIO 16 |
| Knop 2 | naar GND, interne pull-up | GPIO 15 |

De spanningsdeler halveert de spanning van de MQ-2, omdat een pin van de ESP32 maximaal 3,3 V verdraagt.

| Weerstand | Waarde |
|---|---|
| R1 (tussen ESP en DFPlayer) | 1 kΩ |
| R2 tot R6 (alle LED's) | 330 Ω |
| Spanningsdeler van de MQ-2 | 2 x 10 kΩ |

### Voeding

De melder krijgt stroom via een voedingsbord met batterijen. Valt de stroom uit, dan schakelt dat bord over op de batterijen en blijft de melder meten en alarm geven.

Onder de ESP32 zit een jumper:

| Jumper | Functie |
|---|---|
| Erop | De ESP32 krijgt stroom van het voedingsbord (normaal gebruik) |
| Eraf | De ESP32 krijgt stroom van de pc via de COM-poort, om te flashen of mee te lezen |

Haal de jumper er altijd af voor je de USB-kabel aansluit. Zo krijgt de ESP32 nooit stroom van twee kanten.

## Installatie

### 1. Database (Neon)

1. Maak een gratis project op [neon.tech](https://neon.tech).
2. Open de SQL Editor en voer [`setup.sql`](setup.sql) uit.
3. Noteer de host, databasenaam, gebruiker en het wachtwoord.

### 2. Website (Render)

1. Fork deze repository en maak op [render.com](https://render.com) een **Web Service** van je fork. Render gebruikt de [`Dockerfile`](Dockerfile).
2. Vul bij **Environment** deze variabelen in. Zet ze nooit in de code.

| Variabele | Verplicht | Uitleg |
|---|---|---|
| `NEON_HOST`, `NEON_DB`, `NEON_USER`, `NEON_PASS` | ja | Gegevens van je database |
| `NEON_PORT` | nee | Standaard 5432 |
| `BREVO_API_KEY` | voor mails | API-sleutel van [Brevo](https://www.brevo.com) |
| `BREVO_SENDER_EMAIL` | voor mails | Afzender die je in Brevo hebt bevestigd |
| `ALARM_EMAIL` | nee | Krijgt de mail als niemand de melder gekoppeld heeft |
| `APP_URL` | nee | Adres van je site, voor in de QR-codes en de alarmmails |

3. Open de website en registreer een account.
4. Maak dat account admin met de laatste regel uit `setup.sql` en log opnieuw in.

Lokaal proberen kan ook met Docker, met dezelfde variabelen in een bestand `.env` dat je niet commit:

```bash
docker build -t brand-melder .
docker run --env-file .env -p 8080:80 brand-melder
```

### 3. SD-kaart

Zet 15 mp3-bestanden op een FAT32-kaart, met de namen `0001.mp3` tot `0015.mp3`. De eerste 14 zijn gewone muziek, `0015.mp3` is het alarmlied. Ontbreekt dat, dan speelt bij een alarm een gewoon liedje. Kopieer ze één voor één in die volgorde: de DFPlayer nummert ze in de volgorde van kopiëren.

### 4. Melder (Arduino IDE)

1. Installeer het boardpakket **esp32** van Espressif (getest met 3.3.12) en kies je ESP32-S3-bord.
2. Installeer deze bibliotheken. `WiFi`, `HTTPClient`, `Preferences` en `Wire` zitten al in het boardpakket.

| Bibliotheek | Versie |
|---|---|
| WiFiManager | 2.0.17 |
| Adafruit AHTX0 | 2.0.6 |
| ENS160 - Adafruit Fork | 3.0.1 |
| DHT20 | 0.3.3 |
| DFRobotDFPlayerMini | 1.0.6 |

3. Open [`esp_code/esp_code.ino`](esp_code/esp_code.ino).
4. Geef elke melder een eigen nummer bij `#define melder_id`. Controleer dit voor elke upload.
5. Gebruik je een eigen website? Pas dan `serverUrl` aan.
6. Haal de jumper onder de ESP32 eraf, sluit de USB-kabel aan op de COM-poort en upload de code. Laat **Erase All Flash Before Sketch Upload** uit staan, anders vergeet de melder zijn wifi en sleutel. Trek daarna de kabel uit en zet de jumper terug.
7. Verbind met het wifi-netwerk `ESP32_Brandmelder` en kies jouw wifi. Het wachtwoord staat bovenaan in de code bij `PORTAAL_WACHTWOORD`.

### 5. Melder koppelen

1. Maak als admin een QR-code voor het melder-ID op de pagina **QR-codes** en kleef die op de melder.
2. Scan de code met je gsm en log in. De melder staat nu op je dashboard.

### 6. Melder beveiligen met een sleutel

Elke melder maakt bij de eerste start zelf een geheime sleutel. Zolang de website die sleutel niet kent, aanvaardt ze ook berichten zonder sleutel. Zo blijft een melder met oudere code gewoon werken.

1. Zorg dat de melder online is met de nieuwe code.
2. Klik als admin op de pagina **QR-codes** bij die melder op **Nieuwe sleutel toelaten**.
3. Herlaad de pagina na een halve minuut. Er staat dan **Beveiligd met een sleutel**.

Vanaf dan weigert de website berichten voor deze melder zonder de juiste sleutel. Zet je oudere code terug, klik dan eerst op **Sleutel verwijderen**.

## Website

![Dashboard](dashboard.png)

| Pagina | Wat je er doet |
|---|---|
| **Dashboard** | Laatste metingen per melder, grafieken van de laatste 24 uur, meldingen, muziek, liedje en volume, melders een naam geven of ontkoppelen |
| **Admin** | Alarmgrenzen en verzendinterval instellen, grafiek van alle melders over 24 uur of 7 dagen en een tabel met de metingen van de laatste 14 dagen, te filteren per melder |
| **QR-codes** | Koppelcodes maken, vernieuwen en afdrukken, melders beveiligen met een sleutel (alleen admin) |

Een gewone gebruiker ziet alleen de melders die hij zelf gekoppeld heeft.

Valt een melder weg tijdens een alarm, dan blijft het alarm op het dashboard staan tot hij weer contact maakt, met een maximum van 24 uur.

### Beveiliging van de website

- Wachtwoorden worden gehasht bewaard. Na 10 foute pogingen is een e-mailadres 15 minuten geblokkeerd.
- De sessiecookie gaat alleen over HTTPS en is niet leesbaar voor JavaScript.
- Formulieren hebben een geheim token, zodat een andere website ze niet namens jou kan versturen.
- Elke melder kan zijn eigen geheime sleutel hebben. De database bewaart alleen de hash. Een vreemde kan dan geen valse metingen of alarmen sturen.
- Onmogelijke metingen worden niet bewaard. Een alarm gaat altijd door.
- De details van een fout staan alleen in de log van de server.
- De wachtwoorden en sleutels van de website staan in omgevingsvariabelen, niet in de code.

## API en database

De melder stuurt een `POST` met JSON naar `api.php`:

```json
{
  "melder_id": 1,
  "temperatuur": 21.5,
  "luchtvochtigheid": 48.2,
  "co2": 620,
  "mq2_raw": 12,
  "mq2_spanning": 0.01,
  "alarm": false,
  "gedempt": false,
  "reden": "",
  "status": "online"
}
```

De sleutel van de melder zit in de header `X-Melder-Sleutel`. Na een periode zonder wifi stuurt de melder de gemiste metingen na in een lijst `oud`, telkens met `leeftijd`: het aantal seconden sinds de meting.

De server antwoordt met de instellingen voor die melder:

```json
{
  "ok": true,
  "versie": 2,
  "melder": true,
  "muziek": false,
  "gekozen_liedje": 1,
  "volume": 25,
  "co2_drempel": 1000,
  "mq2_drempel": 0.3,
  "verzend_interval": 120
}
```

| Tabel | Inhoud |
|---|---|
| `sensor_data` | Alle metingen met tijdstip |
| `melder_status` | Algemene instellingen, zoals de alarmgrenzen |
| `melder_toestand` | Laatste contact en alarm per melder |
| `melder_bediening` | Muziek, liedje en volume per melder |
| `meldingen` | Logboek, de 20 nieuwste per melder |
| `gebruikers` | Accounts, met gehasht wachtwoord |
| `login_pogingen` | Foute logins van de laatste 15 minuten |
| `melder_koppel` | Geheime koppelcode per melder, voor de QR-code |
| `melder_sleutel` | Hash van de geheime sleutel per melder |
| `melder_namen` | De naam die een gebruiker aan zijn melder geeft |

### Mappen en bestanden

| Bestand | Functie |
|---|---|
| `esp_code/esp_code.ino` | Code van de melder |
| `api.php` | Ontvangt metingen, stuurt instellingen terug en verstuurt mails |
| `dashBoard.php`, `admin.php`, `qr.php` | Pagina's na het inloggen |
| `login.php`, `register.php`, `koppel.php`, `logout.php` | Accounts en melders koppelen |
| `db.php` | Databaseverbinding en gedeelde functies |
| `alarm.php`, `alarm.js`, `alarmbalk.php` | Alarmbalk op elke pagina na het inloggen |
| `toestand.php` | Welke melders zijn online of geven alarm |
| `sessie.php` | Veilige sessie en bescherming van de formulieren |
| `setup.sql` | Maakt de basistabellen aan |

## Uitbreidingen

| Uitbreiding | Hoe | Waar |
|---|---|---|
| Meerdere sensornodes | Twee melders met een eigen ID op dezelfde server | `melder_id` in `esp_code.ino`, tabel op het dashboard |
| Meerdere soorten sensoren | Rook en gas, eCO₂, temperatuur en vocht | `readSensors()` |
| Communicatie in twee richtingen | Alarmgrenzen, muziek, volume en interval gaan van de website naar de melder | `postJson()`, antwoord van `api.php` |
| Automatische actuator | De melder start en stopt het alarm zelf, met een verschil tussen de aan- en uitgrens | `updateCo2()`, `updateTemp()`, `updateMq2()` |
| Beveiligde communicatie | HTTPS; de melder controleert het certificaat van de server | `rootCertificaten` |
| Gebruikers met rollen | Gewone gebruiker en admin, melders koppelen met een geheime QR-code | `login.php`, `koppel.php`, `admin.php` |
| Externe dienst | Alarmmails via de API van Brevo | `stuurAlarmMail()` |
| Metingen bewaren zonder verbinding | De melder onthoudt tot 720 metingen en stuurt ze later na met het juiste tijdstip | `stuurBufferNa()`, `bewaarMeting()` |
| Beveiligde sensornode | Geheime sleutel per melder, toegelaten door de admin | `laadSleutel()`, `sleutelKlopt()` |
| Noodvoeding | Batterijen nemen over bij een stroompanne | Voedingsbord |
| Zelfherstel | Een watchdog herstart de melder als hij 60 seconden vastloopt; wifi, sensoren en mp3-speler blijft hij zelf opnieuw proberen | `startWatchdog()`, `herstelSensoren()`, `herstelMp3()` |
| Uitgebreid dashboard | Trends, alarmgrens in de grafiek en filter per melder | `admin.php` |
| Historiek | Grafieken van 24 uur en 7 dagen en een tabel van 14 dagen | `dashBoard.php`, `admin.php` |
| Docker | De website draait in een container | `Dockerfile` |
| Automatisch uitrollen | Een push naar `main` zet de nieuwe versie online | Render |

## Beperkingen

- **eCO₂ is een schatting.** De ENS160 meet vluchtige stoffen en berekent daaruit een CO₂-waarde. Schoonmaakmiddel of parfum kan die waarde dus ook doen stijgen.
- **De MQ-2 meet ook andere gassen** en is niet geijkt. Daarom tonen we volt en geen ppm.
- **Metingen zonder wifi zitten in het werkgeheugen van de melder.** Bij een meting om de 2 minuten is er plaats voor 24 uur. Start de melder opnieuw op voor ze verstuurd zijn, dan zijn ze verloren.
- **De melder meet zijn batterijniveau niet.** Op het dashboard zie je dus niet hoe vol de batterijen zijn of dat de stroom uitgevallen is.
