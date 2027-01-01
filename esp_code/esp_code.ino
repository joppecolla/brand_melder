#include <WiFi.h>
#include <WiFiClientSecure.h>
#include <WiFiManager.h>
#include <HTTPClient.h>
#include <Preferences.h>
#include <Wire.h>
#include <Adafruit_AHTX0.h>
#include <ScioSense_ENS160.h>
#include <DHT20.h>
#include <DFRobotDFPlayerMini.h>
#include <esp_task_wdt.h>

// --- CONFIGURATIE ---
#define TEMP_ALARM_THRESHOLD 35.0   // °C
#define CO2_HYSTERESE        50     // alarm stopt pas onder (drempel - 50) ppm
#define TEMP_HYSTERESE       1.0    // alarm stopt pas onder (drempel - 1) °C
#define MQ2_HYSTERESE        0.2f   // V (alarm stopt pas onder drempel - hysterese, maar nooit lager dan de halve drempel)

// !!! ELKE MELDER HEEFT EEN EIGEN NUMMER: controleer dit vóór je uploadt !!!
#define melder_id            1

// Wifi-netwerk dat de melder zelf opzet als hij nog geen (bereikbare) wifi kent
#define PORTAAL_NAAM         "ESP32_Brandmelder"
#define PORTAAL_WACHTWOORD   "12345678"

const int           DEFAULT_CO2_ALARM_THRESHOLD = 1000;               // ppm
const float         DEFAULT_MQ2_ALARM_SPANNING  = 0.3f;               // V (sensoruitgang na spanningsdeler)
const unsigned long DEFAULT_VERZEND_INTERVAL_MS = 120000;             // standaard elke 2 minuten
const int           MAX_SAMPLES                 = 120;                // 3600 s / 30 s
unsigned long       verzendIntervalMs = DEFAULT_VERZEND_INTERVAL_MS;
unsigned long       sensorIntervalMs  = 30000;                        // wordt berekend uit het verzendinterval
int                 samplesPerUpload  = 4;                            // wordt berekend uit het verzendinterval
const unsigned long snoozeMs          = 300000;                       // na knop 1: 5 min stil (tijd om te verluchten)
const unsigned long alarmGraceMs      = 60000;                        // 60 s om het alarm te annuleren, daarna pas melding naar de website
const unsigned long alarmPostMinGapMs = 10000;                        // min. tijd tussen alarm-posts
const unsigned long debounceDelay     = 50;
const unsigned long mq2IntervalMs     = 1000;                         // rook wordt elke seconde gemeten, los van het verzendinterval
const int           mq2MetingenNodig  = 3;                            // pas alarm na 3 metingen na elkaar boven de drempel (geen vals alarm door één piek)
const uint32_t      watchdogMs        = 60000;                        // loopt de code 60 s vast, dan herstart de melder vanzelf
const unsigned long nastuurIntervalMs = 5000;                         // tijd tussen twee pakketjes oude metingen
const unsigned long mq2OpwarmMs       = 180000;                       // MQ-2 geeft de eerste 3 min geen alarm (opwarmen)

// I2C-bus voor DHT20
TwoWire I2C_DHT(1);
DHT20 dht20(&I2C_DHT);

// I2C-bus voor AHT20 en ENS160
Adafruit_AHTX0 aht20;
ScioSense_ENS160 ens160(ENS160_I2CADDR_1);

// Pinconfiguratie
#define ENS_INT_PIN    7
#define LED_BLAUW_PIN  4
#define LED_GROEN_PIN  5
#define LED_ROOD_PIN   12   // 3 rode alarm-LEDs
#define MQ2_AO_PIN     6    // Analoge uitgang MQ-2 (via spanningsdeler) op GPIO 6
#define BUTTON1_PIN    16   // Knop 1: annuleren (alarm 5 min stil + muziek stoppen)
#define BUTTON2_PIN    15   // Knop 2: willekeurig liedje starten (niet tijdens een alarm, zet nooit een alarm aan)
                            // Knop 1 + 2 samen: wifi aan/uit (online / lokale modus)

#define DHT_SDA_PIN 8
#define DHT_SCL_PIN 9
#define ENS_SDA_PIN 10
#define ENS_SCL_PIN 11

// MQ-2 spanningsdeler: 2 x 10k
const float MQ2_R1 = 10000.0f;
const float MQ2_R2 = 10000.0f;

// --- DFPLAYER CONFIGURATIE ---
HardwareSerial mp3Serial(1);
DFRobotDFPlayerMini dfPlayer;
const int totaalAantalLiedjes = 14;   // gewone muziek: 0001.mp3 tot 0014.mp3
const int ALARM_LIEDJE = 15;          // ons eigen lied (0015.mp3), speelt alleen bij een alarm
bool alarmLiedjeOK = true;            // false als het niet op de SD-kaart staat: dan speelt een gewoon liedje
const int ALARM_VOLUME = 25;   // alarm altijd luid (DFPlayer: 0-30), los van het dashboard

unsigned long lastSongStart = 0;
const unsigned long songIntervalMs = 300000; // Vangnet: als de melder 'liedje klaar' mist, start na 5 min toch het volgende liedje
bool liedjeKlaar = false;                    // DFPlayer meldde dat het liedje is afgelopen

// Sensorstatus
int co2AlarmThreshold = DEFAULT_CO2_ALARM_THRESHOLD;
float mq2AlarmThreshold = DEFAULT_MQ2_ALARM_SPANNING;
Preferences preferences;
bool dhtOK = false, ahtOK = false, ensOK = false;
bool temperatureAvailable = false;
bool humidityAvailable = false;
bool co2Available = false;
float temperatureC = 0.0f;
float humidityPct = 0.0f;
int   eco2ppm = 0;
float co2Smooth = 0.0f;   
bool  co2Hoog = false;    
bool  tempHoog = false;   
bool  mq2Hoog = false;
int   mq2Raw = 0;
float mq2AdcSpanning = 0.0f;
float mq2SensorSpanning = 0.0f;

// Systeemstatus
bool onlineModus = true;           
bool internetVerbonden = false;
String wifiNaam, wifiCode;      // laatst gebruikte wifi, om na "wifi uit" opnieuw te verbinden
int  serverVersie = 0;             // vanaf 2 kan de server oude metingen en "volgend liedje" verwerken
char sleutel[33] = "";             // geheime sleutel van deze melder, bij de eerste start gemaakt en bewaard in het flashgeheugen
WiFiManager wm;
const unsigned long pingIntervalMs = 15000;  
unsigned long lastPing = 0;

// Alarmstatus
bool manualAlarm = false;          
bool snoozeActive = false;         
unsigned long snoozeStart = 0;
bool alarmAan = false;             
bool vorigeAlarmSituatie = false;  
bool alarmEventPending = false;    
unsigned long lastAlarmPost = 0;
bool alarmPostedBefore = false;
unsigned long alarmStartTijd = 0;  // begin van de huidige alarmperiode (muziek klinkt)
bool alarmGemeld = false;          // 60 s voorbij zonder annuleren -> website krijgt het alarm

// Muziek & Volume
bool remoteMusic = false;
bool remoteGeannuleerd = false;   // dashboard-muziek is met knop 1 geannuleerd
bool localMusic = false;          // liedje gestart met knop 2 (geen alarm!)
bool musicStarted = false;
int gekozenLiedje = 0;
int laatsteLiedje = 0;   // om niet twee keer hetzelfde liedje achter elkaar te kiezen
int vorigGekozenLiedje = -1; 
int liedjeVan = 0;       // melder ging zelf van dit liedje ...
int liedjeNaar = 0;      // ... naar dit liedje; 0 = de server weet het al
bool muziekGestopt = false;   // muziek gestopt met knop 1, nog door te geven aan de website
int huidigVolume = 25;
int vorigVolume = -1;

// Meetbuffer voor de 2-minuten upload
float sampleTemp[MAX_SAMPLES];
float sampleHum[MAX_SAMPLES];
int   sampleCo2[MAX_SAMPLES];
int   sampleMq2Raw[MAX_SAMPLES];
float sampleMq2Volt[MAX_SAMPLES];
int   sampleCount = 0;   
int   tickCount = 0;     

unsigned long previousSensorMillis = 0;
unsigned long previousMq2Millis = 0;
int mq2TeHoog = 0;       // aantal metingen na elkaar boven de drempel

// Metingen die niet verstuurd raakten (geen wifi of server). Bij 720 stuks van 2 minuten is dat 24 uur.
// Is de buffer vol, dan valt de oudste meting weg. Na een herstart is de buffer leeg.
struct OudeMeting {
  unsigned long tijd;
  float temp, hum, mq2Volt;
  int   co2, mq2Raw;
  bool  alarm, gedempt;
};
const int  MAX_BUFFER  = 720;
const int  PER_PAKKET  = 10;
OudeMeting buffer[MAX_BUFFER];
int        bufferStart = 0;
int        bufferAantal = 0;

// Knop-status (moet vóór de eerste functie staan, anders ziet de Arduino-IDE het type niet)
struct Knop {
  uint8_t pin;
  bool stabiel;
  bool laatsteRuw;
  unsigned long wijziging;
};

// Rekent uit hoe vaak er gemeten wordt (max. 30 s tussen metingen)
void stelVerzendIntervalIn(unsigned long ms) {
  verzendIntervalMs = ms;
  samplesPerUpload  = (ms + 29999) / 30000;
  if (samplesPerUpload > MAX_SAMPLES) samplesPerUpload = MAX_SAMPLES;
  sensorIntervalMs  = ms / samplesPerUpload;
  Serial.print(">>> [INTERVAL] Versturen elke ");
  Serial.print(ms / 1000);
  Serial.print(" s, meten elke ");
  Serial.print(sensorIntervalMs / 1000);
  Serial.println(" s");
}

// HTTPS-client
WiFiClientSecure secureClient;
const char* serverUrl = "https://brand-melder.onrender.com/api.php";  

// Root-certificaten om te controleren dat we echt met onze server praten
// (GTS Root R4 = Render nu, GTS Root R1 en ISRG Root X1 = reserve)
const char* rootCertificaten = R"CERT(
-----BEGIN CERTIFICATE-----
MIICCTCCAY6gAwIBAgINAgPlwGjvYxqccpBQUjAKBggqhkjOPQQDAzBHMQswCQYD
VQQGEwJVUzEiMCAGA1UEChMZR29vZ2xlIFRydXN0IFNlcnZpY2VzIExMQzEUMBIG
A1UEAxMLR1RTIFJvb3QgUjQwHhcNMTYwNjIyMDAwMDAwWhcNMzYwNjIyMDAwMDAw
WjBHMQswCQYDVQQGEwJVUzEiMCAGA1UEChMZR29vZ2xlIFRydXN0IFNlcnZpY2Vz
IExMQzEUMBIGA1UEAxMLR1RTIFJvb3QgUjQwdjAQBgcqhkjOPQIBBgUrgQQAIgNi
AATzdHOnaItgrkO4NcWBMHtLSZ37wWHO5t5GvWvVYRg1rkDdc/eJkTBa6zzuhXyi
QHY7qca4R9gq55KRanPpsXI5nymfopjTX15YhmUPoYRlBtHci8nHc8iMai/lxKvR
HYqjQjBAMA4GA1UdDwEB/wQEAwIBhjAPBgNVHRMBAf8EBTADAQH/MB0GA1UdDgQW
BBSATNbrdP9JNqPV2Py1PsVq8JQdjDAKBggqhkjOPQQDAwNpADBmAjEA6ED/g94D
9J+uHXqnLrmvT/aDHQ4thQEd0dlq7A/Cr8deVl5c1RxYIigL9zC2L7F8AjEA8GE8
p/SgguMh1YQdc4acLa/KNJvxn7kjNuK8YAOdgLOaVsjh4rsUecrNIdSUtUlD
-----END CERTIFICATE-----
-----BEGIN CERTIFICATE-----
MIIFVzCCAz+gAwIBAgINAgPlk28xsBNJiGuiFzANBgkqhkiG9w0BAQwFADBHMQsw
CQYDVQQGEwJVUzEiMCAGA1UEChMZR29vZ2xlIFRydXN0IFNlcnZpY2VzIExMQzEU
MBIGA1UEAxMLR1RTIFJvb3QgUjEwHhcNMTYwNjIyMDAwMDAwWhcNMzYwNjIyMDAw
MDAwWjBHMQswCQYDVQQGEwJVUzEiMCAGA1UEChMZR29vZ2xlIFRydXN0IFNlcnZp
Y2VzIExMQzEUMBIGA1UEAxMLR1RTIFJvb3QgUjEwggIiMA0GCSqGSIb3DQEBAQUA
A4ICDwAwggIKAoICAQC2EQKLHuOhd5s73L+UPreVp0A8of2C+X0yBoJx9vaMf/vo
27xqLpeXo4xL+Sv2sfnOhB2x+cWX3u+58qPpvBKJXqeqUqv4IyfLpLGcY9vXmX7w
Cl7raKb0xlpHDU0QM+NOsROjyBhsS+z8CZDfnWQpJSMHobTSPS5g4M/SCYe7zUjw
TcLCeoiKu7rPWRnWr4+wB7CeMfGCwcDfLqZtbBkOtdh+JhpFAz2weaSUKK0Pfybl
qAj+lug8aJRT7oM6iCsVlgmy4HqMLnXWnOunVmSPlk9orj2XwoSPwLxAwAtcvfaH
szVsrBhQf4TgTM2S0yDpM7xSma8ytSmzJSq0SPly4cpk9+aCEI3oncKKiPo4Zor8
Y/kB+Xj9e1x3+naH+uzfsQ55lVe0vSbv1gHR6xYKu44LtcXFilWr06zqkUspzBmk
MiVOKvFlRNACzqrOSbTqn3yDsEB750Orp2yjj32JgfpMpf/VjsPOS+C12LOORc92
wO1AK/1TD7Cn1TsNsYqiA94xrcx36m97PtbfkSIS5r762DL8EGMUUXLeXdYWk70p
aDPvOmbsB4om3xPXV2V4J95eSRQAogB/mqghtqmxlbCluQ0WEdrHbEg8QOB+DVrN
VjzRlwW5y0vtOUucxD/SVRNuJLDWcfr0wbrM7Rv1/oFB2ACYPTrIrnqYNxgFlQID
AQABo0IwQDAOBgNVHQ8BAf8EBAMCAYYwDwYDVR0TAQH/BAUwAwEB/zAdBgNVHQ4E
FgQU5K8rJnEaK0gnhS9SZizv8IkTcT4wDQYJKoZIhvcNAQEMBQADggIBAJ+qQibb
C5u+/x6Wki4+omVKapi6Ist9wTrYggoGxval3sBOh2Z5ofmmWJyq+bXmYOfg6LEe
QkEzCzc9zolwFcq1JKjPa7XSQCGYzyI0zzvFIoTgxQ6KfF2I5DUkzps+GlQebtuy
h6f88/qBVRRiClmpIgUxPoLW7ttXNLwzldMXG+gnoot7TiYaelpkttGsN/H9oPM4
7HLwEXWdyzRSjeZ2axfG34arJ45JK3VmgRAhpuo+9K4l/3wV3s6MJT/KYnAK9y8J
ZgfIPxz88NtFMN9iiMG1D53Dn0reWVlHxYciNuaCp+0KueIHoI17eko8cdLiA6Ef
MgfdG+RCzgwARWGAtQsgWSl4vflVy2PFPEz0tv/bal8xa5meLMFrUKTX5hgUvYU/
Z6tGn6D/Qqc6f1zLXbBwHSs09dR2CQzreExZBfMzQsNhFRAbd03OIozUhfJFfbdT
6u9AWpQKXCBfTkBdYiJ23//OYb2MI3jSNwLgjt7RETeJ9r/tSQdirpLsQBqvFAnZ
0E6yove+7u7Y/9waLd64NnHi/Hm3lCXRSHNboTXns5lndcEZOitHTtNCjv0xyBZm
2tIMPNuzjsmhDYAPexZ3FL//2wmUspO8IFgV6dtxQ/PeEMMA3KgqlbbC1j+Qa3bb
bP6MvPJwNQzcmRk13NfIRmPVNnGuV/u3gm3c
-----END CERTIFICATE-----
-----BEGIN CERTIFICATE-----
MIIFazCCA1OgAwIBAgIRAIIQz7DSQONZRGPgu2OCiwAwDQYJKoZIhvcNAQELBQAw
TzELMAkGA1UEBhMCVVMxKTAnBgNVBAoTIEludGVybmV0IFNlY3VyaXR5IFJlc2Vh
cmNoIEdyb3VwMRUwEwYDVQQDEwxJU1JHIFJvb3QgWDEwHhcNMTUwNjA0MTEwNDM4
WhcNMzUwNjA0MTEwNDM4WjBPMQswCQYDVQQGEwJVUzEpMCcGA1UEChMgSW50ZXJu
ZXQgU2VjdXJpdHkgUmVzZWFyY2ggR3JvdXAxFTATBgNVBAMTDElTUkcgUm9vdCBY
MTCCAiIwDQYJKoZIhvcNAQEBBQADggIPADCCAgoCggIBAK3oJHP0FDfzm54rVygc
h77ct984kIxuPOZXoHj3dcKi/vVqbvYATyjb3miGbESTtrFj/RQSa78f0uoxmyF+
0TM8ukj13Xnfs7j/EvEhmkvBioZxaUpmZmyPfjxwv60pIgbz5MDmgK7iS4+3mX6U
A5/TR5d8mUgjU+g4rk8Kb4Mu0UlXjIB0ttov0DiNewNwIRt18jA8+o+u3dpjq+sW
T8KOEUt+zwvo/7V3LvSye0rgTBIlDHCNAymg4VMk7BPZ7hm/ELNKjD+Jo2FR3qyH
B5T0Y3HsLuJvW5iB4YlcNHlsdu87kGJ55tukmi8mxdAQ4Q7e2RCOFvu396j3x+UC
B5iPNgiV5+I3lg02dZ77DnKxHZu8A/lJBdiB3QW0KtZB6awBdpUKD9jf1b0SHzUv
KBds0pjBqAlkd25HN7rOrFleaJ1/ctaJxQZBKT5ZPt0m9STJEadao0xAH0ahmbWn
OlFuhjuefXKnEgV4We0+UXgVCwOPjdAvBbI+e0ocS3MFEvzG6uBQE3xDk3SzynTn
jh8BCNAw1FtxNrQHusEwMFxIt4I7mKZ9YIqioymCzLq9gwQbooMDQaHWBfEbwrbw
qHyGO0aoSCqI3Haadr8faqU9GY/rOPNk3sgrDQoo//fb4hVC1CLQJ13hef4Y53CI
rU7m2Ys6xt0nUW7/vGT1M0NPAgMBAAGjQjBAMA4GA1UdDwEB/wQEAwIBBjAPBgNV
HRMBAf8EBTADAQH/MB0GA1UdDgQWBBR5tFnme7bl5AFzgAiIyBpY9umbbjANBgkq
hkiG9w0BAQsFAAOCAgEAVR9YqbyyqFDQDLHYGmkgJykIrGF1XIpu+ILlaS/V9lZL
ubhzEFnTIZd+50xx+7LSYK05qAvqFyFWhfFQDlnrzuBZ6brJFe+GnY+EgPbk6ZGQ
3BebYhtF8GaV0nxvwuo77x/Py9auJ/GpsMiu/X1+mvoiBOv/2X/qkSsisRcOj/KK
NFtY2PwByVS5uCbMiogziUwthDyC3+6WVwW6LLv3xLfHTjuCvjHIInNzktHCgKQ5
ORAzI4JMPJ+GslWYHb4phowim57iaztXOoJwTdwJx4nLCgdNbOhdjsnvzqvHu7Ur
TkXWStAmzOVyyghqpZXjFaH3pO3JLF+l+/+sKAIuvtd7u+Nxe5AW0wdeRlN8NwdC
jNPElpzVmbUq4JUagEiuTDkHzsxHpFKVK7q4+63SM1N95R1NbdWhscdCb+ZAJzVc
oyi3B43njTOQ5yOf+1CceWxG1bQVs5ZufpsMljq4Ui0/1lvh+wjChP4kqKOJ2qxq
4RgqsahDYVvTH9w7jXbyLeiNdd8XM2w9U/t7y0Ff/9yi0GE44Za4rF2LN9d11TPA
mRGunUHBcnWEvgJBQl9nJEiU0Zsnvgc/ubhPgXRR4Xq37Z0j4r7g1SgEEzwxA57d
emyPxgcYxn/eR44/KJ4EBs+lVDR3veyJm+kXQ99b21/+jh5Xos1AnX5iItreGCc=
-----END CERTIFICATE-----
)CERT";

// Interrupt van ENS160
volatile bool ensInterruptTriggered = false;
void IRAM_ATTR handleEnsInterrupt() {
  ensInterruptTriggered = true;
}

void ensEnableDataInterrupt() {
  Wire.beginTransmission(ENS160_I2CADDR_1);
  Wire.write(0x11);   
  Wire.write(0x03);
  Wire.endTransmission();
}

void updateCo2(int c) {
  if (c <= 0) return;
  eco2ppm = c;
  co2Available = true;
  co2Smooth = (co2Smooth == 0.0f) ? (float)c : (0.8f * co2Smooth + 0.2f * c);
  if (!co2Hoog && co2Smooth > co2AlarmThreshold) co2Hoog = true;
  else if (co2Hoog && co2Smooth < co2AlarmThreshold - CO2_HYSTERESE) co2Hoog = false;
}

void updateTemp() {
  if (!temperatureAvailable) return;
  if (!tempHoog && temperatureC > TEMP_ALARM_THRESHOLD) tempHoog = true;
  else if (tempHoog && temperatureC < TEMP_ALARM_THRESHOLD - TEMP_HYSTERESE) tempHoog = false;
}

void updateMq2() {
  if (millis() < mq2OpwarmMs) return;   // sensor warmt nog op
  mq2TeHoog = (mq2SensorSpanning > mq2AlarmThreshold) ? mq2TeHoog + 1 : 0;
  float stopGrens = mq2AlarmThreshold - fminf(MQ2_HYSTERESE, mq2AlarmThreshold / 2.0f);
  if (!mq2Hoog && mq2TeHoog >= mq2MetingenNodig) mq2Hoog = true;
  else if (mq2Hoog && mq2SensorSpanning < stopGrens) mq2Hoog = false;
}

// Gemiddelde van 16 metingen, want één meting van de ESP32 schommelt
void leesMq2() {
  long rawSom = 0, mvSom = 0;
  for (int i = 0; i < 16; i++) {
    rawSom += analogRead(MQ2_AO_PIN);
    mvSom  += analogReadMilliVolts(MQ2_AO_PIN);
  }
  mq2Raw = rawSom / 16;
  mq2AdcSpanning = mvSom / 16.0f / 1000.0f;
  mq2SensorSpanning = mq2AdcSpanning * ((MQ2_R1 + MQ2_R2) / MQ2_R2);
  updateMq2();
}

void readCo2ForAlarm() {
  if (!ensOK) return;
  ens160.measure(true);
  updateCo2(ens160.geteCO2());
}

void readSensors() {
  float dhtTemperature = NAN, ahtTemperature = NAN;
  float dhtHumidity = NAN, ahtHumidity = NAN;

  if (dhtOK && dht20.read() == 0) {
    dhtTemperature = dht20.getTemperature();
    dhtHumidity = dht20.getHumidity();
  }

  if (ahtOK) {
    sensors_event_t humidity, temp;
    aht20.getEvent(&humidity, &temp);
    ahtTemperature = temp.temperature;
    ahtHumidity = humidity.relative_humidity;
  }

  bool dhtTempValid = !isnan(dhtTemperature);
  bool ahtTempValid = !isnan(ahtTemperature);

  if (dhtTempValid && ahtTempValid) { temperatureC = (dhtTemperature + ahtTemperature) / 2.0f; temperatureAvailable = true; }
  else if (dhtTempValid)            { temperatureC = dhtTemperature; temperatureAvailable = true; }
  else if (ahtTempValid)            { temperatureC = ahtTemperature; temperatureAvailable = true; }
  else                              { temperatureAvailable = false; }

  bool dhtHumValid = !isnan(dhtHumidity) && dhtHumidity >= 0.0f && dhtHumidity <= 100.0f;
  bool ahtHumValid = !isnan(ahtHumidity) && ahtHumidity >= 0.0f && ahtHumidity <= 100.0f;

  if (dhtHumValid && ahtHumValid) { humidityPct = (dhtHumidity + ahtHumidity) / 2.0f; humidityAvailable = true; }
  else if (dhtHumValid)         { humidityPct = dhtHumidity; humidityAvailable = true; }
  else if (ahtHumValid)         { humidityPct = ahtHumidity; humidityAvailable = true; }
  else                          { humidityAvailable = false; }

  updateTemp();

  if (ensOK) {
    ens160.measure(true);
    int c = ens160.geteCO2();
    if (c > 0) updateCo2(c);
    else       co2Available = false;
  }
}

const char* alarmReden() {
  if (manualAlarm) return "handmatig";
  if (mq2Hoog) return "mq2";
  if (co2Hoog) return "co2";
  if (tempHoog) return "temperatuur";
  return "";
}

String statusFields(const char* status, bool alarm, bool gedempt) {
  String s = ",\"melder_id\":" + String(melder_id);
  s += ",\"batterij\":100";
  s += ",\"alarm\":" + String(alarm ? "true" : "false");
  s += ",\"gedempt\":" + String(gedempt ? "true" : "false");
  s += ",\"reden\":\"" + String(alarm ? alarmReden() : "") + "\"";
  if (liedjeVan > 0) s += ",\"liedje_van\":" + String(liedjeVan) + ",\"liedje_naar\":" + String(liedjeNaar);
  if (localMusic) s += ",\"muziek_start\":" + String(laatsteLiedje);   // gestart met knop 2: ook op de website tonen
  else if (muziekGestopt) s += ",\"muziek_stop\":" + String(gekozenLiedje);   // met het liedje erbij: een nieuwere keuze op de website wint
  s += ",\"status\":\"" + String(status) + "\"";
  return s;
}

// Leest een getal uit het antwoord van de server; ontbreekt het, dan krijg je 'anders' terug
float jsonGetal(const String& antwoord, const char* veld, float anders) {
  String zoek = "\"" + String(veld) + "\":";
  int positie = antwoord.indexOf(zoek);
  if (positie < 0) return anders;
  int begin = positie + zoek.length();
  int einde = antwoord.indexOf(',', begin);
  if (einde < 0) einde = antwoord.indexOf('}', begin);
  return antwoord.substring(begin, einde).toFloat();
}

bool postJson(const String& body, int wachttijdMs = 3000) {
  if (WiFi.status() != WL_CONNECTED) {
    internetVerbonden = false;
    return false;
  }

  HTTPClient http;
  http.setConnectTimeout(3000);
  http.setTimeout(wachttijdMs);

  if (!http.begin(secureClient, serverUrl)) {
    internetVerbonden = false;
    return false;
  }

  http.addHeader("Content-Type", "application/json");
  http.addHeader("X-Melder-Sleutel", sleutel);
  int code = http.POST(body);
  bool ok = false;

  if (code == 200) {
    String response = http.getString();
    Serial.println("===== SERVER =====");
    Serial.println(response);
    Serial.println("==================");
    internetVerbonden = true;
    ok = true;
    lastPing = millis();

    serverVersie = (int)jsonGetal(response, "versie", 0);

    // De website kent de muziek van knop 2 nu ook: vanaf hier gewoon verder als muziek via de website
    if (localMusic && response.indexOf("\"muziek\":true") != -1 && (int)jsonGetal(response, "gekozen_liedje", 0) == laatsteLiedje) {
      localMusic = false;
      remoteMusic = true;
      remoteGeannuleerd = false;
      musicStarted = true;
      gekozenLiedje = laatsteLiedje;
      vorigGekozenLiedje = laatsteLiedje;   // het speelt al, niet opnieuw beginnen
    }

    if (response.indexOf("\"muziek\":true") != -1) {
      if (!remoteMusic) {
        remoteMusic = true;
        remoteGeannuleerd = false;
        musicStarted = false;
      }
    }
    else if (response.indexOf("\"muziek\":false") != -1) {
      if (remoteMusic) {   // alleen stoppen op het moment dat het dashboard de muziek uitzet
        remoteMusic = false;
        remoteGeannuleerd = false;
        musicStarted = false;
        vorigGekozenLiedje = -1;     // bij opnieuw starten het gekozen liedje spelen, geen willekeurig
        if (!alarmAan && !localMusic) dfPlayer.pause();
      }
    }

    // Gekozen liedje. De server kent nu ook ons 'volgend liedje', of iemand koos intussen een ander
    int nieuwLiedje = (int)jsonGetal(response, "gekozen_liedje", gekozenLiedje);
    if (nieuwLiedje != gekozenLiedje) remoteGeannuleerd = false;   // na knop 1 een ander liedje gekozen: weer spelen
    gekozenLiedje = nieuwLiedje;
    liedjeVan = 0;
    muziekGestopt = false;

    // Volume (tijdens een alarm blijft het alarmvolume staan)
    huidigVolume = constrain((int)jsonGetal(response, "volume", huidigVolume), 0, 30);
    if (huidigVolume != vorigVolume && !alarmAan) {
      dfPlayer.volume(huidigVolume);
      vorigVolume = huidigVolume;
      Serial.print(">>> [MP3] Volume aangepast via dashboard: ");
      Serial.println(huidigVolume);
    }

    // Alarmgrenzen en verzendinterval (ingesteld via admin). Alleen bewaren als er iets verandert.
    int   nieuweCo2 = (int)jsonGetal(response, "co2_drempel", co2AlarmThreshold);
    float nieuweMq2 = jsonGetal(response, "mq2_drempel", mq2AlarmThreshold);
    long  seconden  = (long)jsonGetal(response, "verzend_interval", verzendIntervalMs / 1000);

    preferences.begin("brandmelder", false);
    if (nieuweCo2 >= 1 && nieuweCo2 <= 5000 && nieuweCo2 != co2AlarmThreshold) {
      co2AlarmThreshold = nieuweCo2;
      preferences.putInt("co2threshold", co2AlarmThreshold);
    }
    if (nieuweMq2 >= 0.05f && nieuweMq2 <= 5.0f && fabsf(nieuweMq2 - mq2AlarmThreshold) > 0.001f) {
      mq2AlarmThreshold = nieuweMq2;
      preferences.putFloat("mq2threshold", mq2AlarmThreshold);
    }
    if (seconden >= 10 && seconden <= 3600 && (unsigned long)seconden * 1000UL != verzendIntervalMs) {
      stelVerzendIntervalIn((unsigned long)seconden * 1000UL);
      sampleCount = 0;   // een halve reeks met het oude ritme niet meer gebruiken
      tickCount = 0;
      preferences.putULong("verzendint", verzendIntervalMs);
    }
    preferences.end();
  } else if (code == 403) {
    internetVerbonden = true;
    Serial.println(">>> [SERVER] Geweigerd: de sleutel klopt niet. Laat op de pagina QR-codes een nieuwe sleutel toe.");
  } else {
    internetVerbonden = false;
  }
  http.end();
  return ok;
}

bool sendPing(const char* status) {
  String body = "{\"ping\":true" + statusFields(status, vorigeAlarmSituatie, vorigeAlarmSituatie && snoozeActive) + "}";
  return postJson(body);
}

// De gewone velden van één meting, zonder haakjes
String meetVelden(float temp, float hum, int co2, int mq2RawVal, float mq2VoltVal) {
  String s = "\"temperatuur\":" + String(temp, 2) + ",\"co2\":" + String(co2);
  if (hum >= 0.0f && hum <= 100.0f) s += ",\"luchtvochtigheid\":" + String(hum, 1);
  s += ",\"mq2_raw\":" + String(mq2RawVal);
  s += ",\"mq2_spanning\":" + String(mq2VoltVal, 3);
  return s;
}

bool metingGeldig(float temp, int co2) {
  return temp > -20 && temp < 80 && co2 > 300;
}

// Geeft true als de server de meting ontvangen heeft
bool sendMeasurements(float temp, float hum, int co2, int mq2RawVal, float mq2VoltVal, bool alarm, bool gedempt, int aantalMetingen) {
  if (!onlineModus || !metingGeldig(temp, co2)) return false;

  Serial.println("\n>>> [SERVER] Bezig met versturen van meting...");
  String body = "{" + meetVelden(temp, hum, co2, mq2RawVal, mq2VoltVal);
  body += statusFields("online", alarm, gedempt);
  body += ",\"metingen\":" + String(aantalMetingen) + "}";

  bool ok = postJson(body);
  Serial.println(ok ? ">>> [SERVER] Meting succesvol verzonden!" : ">>> [SERVER] Versturen mislukt.");
  Serial.println("--------------------------------------------------");
  return ok;
}

// Meting onthouden om ze later alsnog te versturen
void bewaarVoorLater(float temp, float hum, int co2, int mq2RawVal, float mq2VoltVal, bool alarm, bool gedempt) {
  if (bufferAantal == MAX_BUFFER) {          // vol: de oudste valt weg
    bufferStart = (bufferStart + 1) % MAX_BUFFER;
    bufferAantal--;
  }
  OudeMeting& m = buffer[(bufferStart + bufferAantal) % MAX_BUFFER];
  m.tijd = millis();
  m.temp = temp;  m.hum = hum;  m.co2 = co2;
  m.mq2Raw = mq2RawVal;  m.mq2Volt = mq2VoltVal;
  m.alarm = alarm;  m.gedempt = gedempt;
  bufferAantal++;
  Serial.print(">>> [BUFFER] Meting bewaard voor later. Aantal: ");
  Serial.println(bufferAantal);
}

// Stuurt de oudste bewaarde metingen na, met erbij hoeveel seconden geleden ze gemeten zijn
void stuurBufferNa() {
  int aantal = min(bufferAantal, PER_PAKKET);
  String body;
  body.reserve(aantal * 140 + 300);
  body = "{\"ping\":true" + statusFields("online", vorigeAlarmSituatie, vorigeAlarmSituatie && snoozeActive) + ",\"oud\":[";
  for (int i = 0; i < aantal; i++) {
    const OudeMeting& m = buffer[(bufferStart + i) % MAX_BUFFER];
    if (i > 0) body += ",";
    body += "{\"leeftijd\":" + String((millis() - m.tijd) / 1000UL + 1) + ",";
    body += meetVelden(m.temp, m.hum, m.co2, m.mq2Raw, m.mq2Volt);
    body += ",\"alarm\":" + String(m.alarm ? "true" : "false");
    body += ",\"gedempt\":" + String(m.gedempt ? "true" : "false") + "}";
  }
  body += "]}";
  if (postJson(body, 8000)) {   // de server heeft voor een pakket meer tijd nodig
    bufferStart = (bufferStart + aantal) % MAX_BUFFER;
    bufferAantal -= aantal;
    Serial.print(">>> [BUFFER] Nagestuurd. Nog over: ");
    Serial.println(bufferAantal);
  }
}

void uploadAverage() {
  if (sampleCount > 0) {
    float tSum = 0.0f;
    float hSum = 0.0f;
    int   hCount = 0;
    long  cSum = 0;
    long  mq2RawSum = 0;
    float mq2VoltSum = 0.0f;

    for (int i = 0; i < sampleCount; i++) {
      tSum += sampleTemp[i];
      cSum += sampleCo2[i];
      mq2RawSum += sampleMq2Raw[i];
      mq2VoltSum += sampleMq2Volt[i];
      if (sampleHum[i] >= 0.0f && sampleHum[i] <= 100.0f) {
        hSum += sampleHum[i];
        hCount++;
      }
    }

    float tAvg = tSum / sampleCount;
    float hAvg = (hCount > 0) ? (hSum / hCount) : -1.0f;
    int   cAvg = cSum / sampleCount;
    int   mq2RawAvg = mq2RawSum / sampleCount;
    float mq2VoltAvg = mq2VoltSum / sampleCount;
    bool  situatie = vorigeAlarmSituatie;

    if (!sendMeasurements(tAvg, hAvg, cAvg, mq2RawAvg, mq2VoltAvg, situatie, situatie && snoozeActive, sampleCount)
        && metingGeldig(tAvg, cAvg)) {
      bewaarVoorLater(tAvg, hAvg, cAvg, mq2RawAvg, mq2VoltAvg, situatie, situatie && snoozeActive);
    }
  }
  sampleCount = 0;
  tickCount = 0;
}

void playRandomSong() {
  int willekeurigNummer;
  do {
    willekeurigNummer = random(1, totaalAantalLiedjes + 1);
  } while (willekeurigNummer == laatsteLiedje && totaalAantalLiedjes > 1);
  laatsteLiedje = willekeurigNummer;
  lastSongStart = millis();
  liedjeKlaar = false;
  dfPlayer.play(willekeurigNummer);
  Serial.print(">>> [MP3] Willekeurig liedje gestart: ");
  Serial.println(willekeurigNummer);
}

// Bij een alarm ons eigen lied. Staat het niet op de SD-kaart, dan een gewoon liedje: een alarm mag nooit stil zijn.
void playAlarmSong() {
  if (!alarmLiedjeOK) { playRandomSong(); return; }
  lastSongStart = millis();
  liedjeKlaar = false;
  dfPlayer.play(ALARM_LIEDJE);
  Serial.println(">>> [MP3] Alarmlied gestart.");
}

// ---------- KNOPPEN ----------
// Geeft true zolang de knop (ontdenderd) ingedrukt is
bool leesKnop(Knop& k, unsigned long now) {
  bool ruw = (digitalRead(k.pin) == LOW);
  if (ruw != k.laatsteRuw) {
    k.laatsteRuw = ruw;
    k.wijziging = now;
  }
  if (now - k.wijziging >= debounceDelay) k.stabiel = ruw;
  return k.stabiel;
}

// WiFiManager bewaart de wifi niet meer zodra die helemaal uitgaat, daarom onthouden we ze zelf
void onthoudWifi() {
  if (WiFi.status() != WL_CONNECTED) return;
  wifiNaam = WiFi.SSID();
  wifiCode = WiFi.psk();
}

void verbindWifi() {
  WiFi.mode(WIFI_STA);
  if (wifiNaam.length() > 0) WiFi.begin(wifiNaam.c_str(), wifiCode.c_str());
  else WiFi.begin();
}

// Knop 1 + 2: wifi aan/uit
void wifiWissel() {
  onlineModus = !onlineModus;
  if (wm.getConfigPortalActive()) wm.stopConfigPortal();
  if (!onlineModus) {
    Serial.println(">>> [KNOP 1+2] LOKALE MODUS (WiFi uit).");
    onthoudWifi();
    if (WiFi.status() == WL_CONNECTED) sendPing("lokaal");   // dashboard laten weten
    WiFi.disconnect(true);
    WiFi.mode(WIFI_OFF);
    internetVerbonden = false;
  } else {
    Serial.println(">>> [KNOP 1+2] Online modus. Verbinden met WiFi...");
    verbindWifi();
    unsigned long startConnect = millis();
    while (WiFi.status() != WL_CONNECTED && millis() - startConnect < 5000) delay(100);
    internetVerbonden = (WiFi.status() == WL_CONNECTED);
    Serial.println(internetVerbonden ? ">>> [WIFI] Verbonden." : ">>> [WIFI] Nog niet verbonden, we blijven proberen.");
    if (internetVerbonden) sendPing("online");
  }
}

// Knop 1 alleen: annuleren. Alarm 5 min stil en alle muziek stoppen.
void knop1Annuleer() {
  Serial.println(">>> [KNOP 1] Annuleren.");
  if (alarmAan) {
    snoozeActive = true;            // alarm blijft 5 min uit, komt daarna terug als de waarde nog te hoog is
    snoozeStart = millis();
  }
  localMusic = false;
  if (remoteMusic) {
    remoteGeannuleerd = true;       // dashboard-muziek niet automatisch herstarten
    muziekGestopt = true;           // en de website meteen laten weten dat de muziek uit is
    lastPing = millis() - pingIntervalMs;
  }
  dfPlayer.pause();
}

// Knop 2 alleen: willekeurig liedje. Zet GEEN alarm aan, alleen muziek.
void knop2Muziek() {
  if (alarmAan) {
    Serial.println(">>> [KNOP 2] Geblokkeerd: er gaat een alarm af.");
    return;
  }
  Serial.println(">>> [KNOP 2] Willekeurig liedje (geen alarm).");
  localMusic = true;
  muziekGestopt = false;
  liedjeVan = 0;
  playRandomSong();
  lastPing = millis() - pingIntervalMs;   // de website meteen laten weten
}

// Leest de sleutel uit het flashgeheugen, of maakt er bij de eerste start één.
// Na het starten van de wifi, want dan zijn de toevalsgetallen van de ESP32 echt willekeurig.
void laadSleutel() {
  preferences.begin("brandmelder", false);
  String bewaard = preferences.getString("sleutel", "");
  if (bewaard.length() != 32) {
    uint8_t toeval[16];
    esp_fill_random(toeval, sizeof(toeval));
    for (int i = 0; i < 16; i++) sprintf(sleutel + 2 * i, "%02x", toeval[i]);
    preferences.putString("sleutel", sleutel);
  } else {
    strlcpy(sleutel, bewaard.c_str(), sizeof(sleutel));
  }
  preferences.end();
}

// Herstart de melder als de code langer dan watchdogMs vastloopt
void startWatchdog() {
  esp_task_wdt_config_t instelling = { .timeout_ms = watchdogMs, .idle_core_mask = 0, .trigger_panic = true };
  if (esp_task_wdt_reconfigure(&instelling) != ESP_OK) esp_task_wdt_init(&instelling);
  enableLoopWDT();
}

void setup() {
  Serial.begin(115200);
  delay(500);

  analogReadResolution(12);
  analogSetPinAttenuation(MQ2_AO_PIN, ADC_11db);

  mp3Serial.begin(9600, SERIAL_8N1, 18, 17); 
  if (!dfPlayer.begin(mp3Serial)) {
    Serial.println("DFPlayer Mini kon niet worden gestart! Controleer de bedrading.");
  } else {
    Serial.println("DFPlayer Mini online!");
    dfPlayer.volume(huidigVolume);
    int aantal = dfPlayer.readFileCounts();   // -1 = geen antwoord, dan proberen we het gewoon
    if (aantal >= 0 && aantal < ALARM_LIEDJE) alarmLiedjeOK = false;
    Serial.print("Aantal liedjes op de SD-kaart: ");
    Serial.println(aantal);
    if (!alarmLiedjeOK) Serial.println("LET OP: het alarmlied (0015.mp3) ontbreekt.");
  }

  preferences.begin("brandmelder", true);
  int opgeslagenDrempel = preferences.getInt("co2threshold", DEFAULT_CO2_ALARM_THRESHOLD);
  float opgeslagenMq2 = preferences.getFloat("mq2threshold", DEFAULT_MQ2_ALARM_SPANNING);
  unsigned long opgeslagenInterval = preferences.getULong("verzendint", DEFAULT_VERZEND_INTERVAL_MS);
  preferences.end();

  if (opgeslagenDrempel >= 1 && opgeslagenDrempel <= 5000) {
    co2AlarmThreshold = opgeslagenDrempel;
  }

  if (opgeslagenMq2 >= 0.05f && opgeslagenMq2 <= 5.0f) {
    mq2AlarmThreshold = opgeslagenMq2;
  }

  if (opgeslagenInterval >= 10000 && opgeslagenInterval <= 3600000) {
    stelVerzendIntervalIn(opgeslagenInterval);
  } else {
    stelVerzendIntervalIn(DEFAULT_VERZEND_INTERVAL_MS);
  }

  pinMode(LED_BLAUW_PIN, OUTPUT);
  pinMode(LED_GROEN_PIN, OUTPUT);
  pinMode(ENS_INT_PIN, INPUT_PULLUP);
  pinMode(BUTTON1_PIN, INPUT_PULLUP);
  pinMode(BUTTON2_PIN, INPUT_PULLUP);

  digitalWrite(LED_BLAUW_PIN, HIGH);
  digitalWrite(LED_GROEN_PIN, LOW);

  pinMode(LED_ROOD_PIN, OUTPUT);
  digitalWrite(LED_ROOD_PIN, LOW);

  I2C_DHT.begin(DHT_SDA_PIN, DHT_SCL_PIN, 100000);
  Wire.begin(ENS_SDA_PIN, ENS_SCL_PIN, 100000);

  dhtOK = dht20.begin();
  ahtOK = aht20.begin(&Wire);
  ensOK = ens160.begin();

  if (ensOK) {
    ensEnableDataInterrupt();              
    ens160.setMode(ENS160_OPMODE_STD);
  }

  attachInterrupt(digitalPinToInterrupt(ENS_INT_PIN), handleEnsInterrupt, FALLING);

  // Geen wifi? Dan zet de melder 2 minuten zijn eigen netwerk op, maar hij blijft intussen meten en alarm geven.
  // Daarna blijft hij elke 10 s proberen, bijvoorbeeld tot de router na een stroompanne weer opgestart is.
  wm.setConnectTimeout(20);
  wm.setConfigPortalTimeout(120);
  wm.setConfigPortalBlocking(false);
  internetVerbonden = wm.autoConnect(PORTAAL_NAAM, PORTAAL_WACHTWOORD);

  laadSleutel();
  secureClient.setCACert(rootCertificaten);
  secureClient.setHandshakeTimeout(8);   // seconden; standaard is dat 2 minuten
  previousSensorMillis = millis();
  if (internetVerbonden) sendPing("online");
  startWatchdog();
}

void loop() {
  unsigned long now = millis();

  // --- KNOPPEN ---
  // Knop 1 alleen: annuleren | Knop 2 alleen: willekeurig liedje | Knop 1 + 2: wifi aan/uit
  // Een losse knop werkt bij het loslaten, zodat een combinatie niet per ongeluk ook een losse actie start.
  static Knop knop1 = {BUTTON1_PIN, false, false, 0};
  static Knop knop2 = {BUTTON2_PIN, false, false, 0};
  static bool vorige1 = false, vorige2 = false, combo = false;

  bool k1 = leesKnop(knop1, now);
  bool k2 = leesKnop(knop2, now);

  if (k1 && k2 && !combo) {
    combo = true;
    wifiWissel();
  }
  if (!k1 && vorige1 && !combo) knop1Annuleer();
  if (!k2 && vorige2 && !combo) knop2Muziek();
  if (!k1 && !k2) combo = false;
  vorige1 = k1;
  vorige2 = k2;

  if (ensInterruptTriggered) {
    ensInterruptTriggered = false;
    readCo2ForAlarm();
  }

  if (snoozeActive && millis() - snoozeStart >= snoozeMs) {
    snoozeActive = false;
    Serial.println(">>> [ALARM] Snooze voorbij.");
  }

  if (now - previousMq2Millis >= mq2IntervalMs) {
    previousMq2Millis = now;
    leesMq2();
  }

  if (now - previousSensorMillis >= sensorIntervalMs) {
    previousSensorMillis = now;
    readSensors();
    if (temperatureAvailable && co2Available) {
      sampleTemp[sampleCount] = temperatureC;
      sampleHum[sampleCount]  = humidityAvailable ? humidityPct : -1.0f;
      sampleCo2[sampleCount]  = eco2ppm;
      sampleMq2Raw[sampleCount]  = mq2Raw;
      sampleMq2Volt[sampleCount] = mq2SensorSpanning;
      sampleCount++;
    }
    tickCount++;
  }

  // --- ALARMSITUATIE BEPALEN ---
  bool overDrempel = co2Hoog || tempHoog || mq2Hoog;
  if (!overDrempel) snoozeActive = false;   // lucht is weer goed: bij een nieuw gevaar meteen alarm
  bool nieuwAlarmAan = overDrempel && !snoozeActive;   // alarmmuziek: je hoort het meteen

  // Nieuwe alarmperiode: vanaf nu 60 s om te annuleren met knop 1
  if (nieuwAlarmAan && !alarmAan) {
    alarmStartTijd = now;
    dfPlayer.volume(ALARM_VOLUME);   // altijd luid, ook als het dashboard-volume laag staat
    Serial.println(">>> [ALARM] Alarm! Je hebt 60 s om te annuleren met knop 1.");
  }
  // Niet geannuleerd binnen 60 s: nu pas melden aan de website
  if (nieuwAlarmAan && !alarmGemeld && now - alarmStartTijd >= alarmGraceMs) {
    alarmGemeld = true;
    Serial.println(">>> [ALARM] Niet geannuleerd: alarm wordt naar de website gestuurd.");
  }
  if (!overDrempel) alarmGemeld = false;   // alarm voorbij
  bool alarmSituatie = alarmGemeld;                      // dit gaat naar de website

  // Alarm net afgelopen of geannuleerd: alarmmuziek stoppen, daarna mag dashboard-muziek weer
  if (alarmAan && !nieuwAlarmAan) {
    dfPlayer.pause();
    dfPlayer.volume(huidigVolume);   // volume van het dashboard weer terugzetten
    musicStarted = false;
    vorigGekozenLiedje = -1;
  }

  // DFPlayer laat weten wanneer een liedje is afgelopen
  if (dfPlayer.available()) {
    uint8_t soort = dfPlayer.readType();
    int waarde = dfPlayer.read();
    if (soort == DFPlayerPlayFinished && millis() - lastSongStart > 2000) {   // 2 s: dubbele meldingen negeren
      liedjeKlaar = true;
    }
    // Alarmlied niet gevonden: meteen overschakelen op een gewoon liedje
    if (soort == DFPlayerError && (waarde == FileIndexOut || waarde == FileMismatch) && alarmAan && alarmLiedjeOK) {
      alarmLiedjeOK = false;
      liedjeKlaar = true;
    }
  }

  // ===== ALARM =====
  if (nieuwAlarmAan) {
    // Alarmlied bij het begin van het alarm, en opnieuw telkens als het afgelopen is
    if (!alarmAan || liedjeKlaar || (millis() - lastSongStart >= songIntervalMs)) {
      playAlarmSong();
      localMusic = false;
    }
  }
  // ===== MUZIEK VIA WEBSITE =====
  else if (remoteMusic && !remoteGeannuleerd) {
    if (gekozenLiedje > 0 && gekozenLiedje != vorigGekozenLiedje) {
      dfPlayer.play(gekozenLiedje);
      laatsteLiedje = gekozenLiedje;
      lastSongStart = now;
      liedjeKlaar = false;
      localMusic = false;
      vorigGekozenLiedje = gekozenLiedje;
      musicStarted = true;
      
      Serial.print(">>> [MP3] Liedje gestart via dashboard: ");
      Serial.println(gekozenLiedje);
    }
    else if (!musicStarted) {
      playRandomSong();
      localMusic = false;
      musicStarted = true;
    }
    // Liedje afgelopen: handmatig gekozen -> volgend nummer, willekeurig -> ander willekeurig liedje
    else if (liedjeKlaar) {
      liedjeKlaar = false;
      if (gekozenLiedje > 0) {
        int volgend = (laatsteLiedje % totaalAantalLiedjes) + 1;   // na het laatste liedje weer bij 1 beginnen
        dfPlayer.play(volgend);
        laatsteLiedje = volgend;
        if (serverVersie >= 2) {   // ook het dashboard toont dan het nieuwe liedje
          if (liedjeVan == 0) liedjeVan = gekozenLiedje;
          liedjeNaar = volgend;
          gekozenLiedje = volgend;
          vorigGekozenLiedje = volgend;
          lastPing = now - pingIntervalMs;
        }
        lastSongStart = now;
        Serial.print(">>> [MP3] Volgend liedje: ");
        Serial.println(volgend);
      } else {
        playRandomSong();
      }
    }
  }
  // ===== MUZIEK VIA KNOP 2 (geen alarm) =====
  else if (localMusic) {
    musicStarted = false;
    if (liedjeKlaar) {      // liedje afgelopen: een ander willekeurig liedje, tot je knop 1 indrukt
      liedjeKlaar = false;
      playRandomSong();
    }
  }
  // ===== ALLES UIT =====
  else {
    if (alarmAan) {
      dfPlayer.pause();
      Serial.println(">>> [MP3] Muziek gestopt.");
    }
    musicStarted = false;
    liedjeKlaar = false;
  }
  
  alarmAan = nieuwAlarmAan;

  if (alarmSituatie != vorigeAlarmSituatie) {
    vorigeAlarmSituatie = alarmSituatie;
    alarmEventPending = true;
  }

  if (alarmEventPending && (!alarmPostedBefore || now - lastAlarmPost >= alarmPostMinGapMs)) {
    alarmEventPending = false;
    if (onlineModus && WiFi.status() == WL_CONNECTED) {
      float humNu = humidityAvailable ? humidityPct : -1.0f;
      sendMeasurements(temperatureC, humNu, eco2ppm, mq2Raw, mq2SensorSpanning, alarmSituatie, snoozeActive, 1);
      lastAlarmPost = millis();
      alarmPostedBefore = true;
    }
  }

  if (tickCount >= samplesPerUpload) {
    uploadAverage();   // zonder wifi gaat het gemiddelde naar de buffer
  }

  // Bewaarde metingen nasturen, maar nooit tijdens een alarm
  static unsigned long lastNastuur = 0;
  if (bufferAantal > 0 && serverVersie >= 2 && !alarmAan && onlineModus && WiFi.status() == WL_CONNECTED
      && now - lastNastuur >= nastuurIntervalMs) {
    lastNastuur = now;
    stuurBufferNa();
  }

  static unsigned long lastReconnect = 0;
  if (wm.getConfigPortalActive()) {
    wm.process();
    lastReconnect = now;
  }
  else if (onlineModus && WiFi.status() != WL_CONNECTED && now - lastReconnect >= 10000) {
    lastReconnect = now;
    Serial.println(">>> [WIFI] Opnieuw verbinden...");
    verbindWifi();
  }

  if (onlineModus && WiFi.status() == WL_CONNECTED && millis() - lastPing >= pingIntervalMs) {   // millis(): lastPing kan net na "now" gezet zijn
    lastPing = millis();
    sendPing("online");
  }

  digitalWrite(LED_BLAUW_PIN, !alarmAan ? HIGH : LOW);   // uit tijdens een alarm
  digitalWrite(LED_ROOD_PIN, alarmAan ? HIGH : LOW);   // rood = alarm

  if (onlineModus) {
    internetVerbonden = (WiFi.status() == WL_CONNECTED);
    digitalWrite(LED_GROEN_PIN, (internetVerbonden && !alarmAan) ? HIGH : LOW);   // uit tijdens een alarm
  } else {
    digitalWrite(LED_GROEN_PIN, LOW);
  }

  delay(2);
}
