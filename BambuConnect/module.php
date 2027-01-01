<?php

declare(strict_types=1);

class BambuConnect extends IPSModuleStrict
{
    private const OFFLINE_TIMEOUT_SECONDS = 120;

    private const STATUS_VARIABLES = [
        ['ident' => 'PrinterStatus', 'name' => 'Status', 'type' => 3, 'profile' => ''],
        ['ident' => 'PrintName', 'name' => 'Druckname', 'type' => 3, 'profile' => ''],
        ['ident' => 'Progress', 'name' => 'Fortschritt', 'type' => 1, 'profile' => '~Intensity.100'],
        ['ident' => 'RemainingMinutes', 'name' => 'Restzeit Minuten', 'type' => 1, 'profile' => ''],
        ['ident' => 'RemainingText', 'name' => 'Restzeit Text', 'type' => 3, 'profile' => ''],
        ['ident' => 'NozzleTemperature', 'name' => 'Nozzle Ist', 'type' => 2, 'profile' => '~Temperature'],
        ['ident' => 'NozzleTargetTemperature', 'name' => 'Nozzle Soll', 'type' => 2, 'profile' => '~Temperature'],
        ['ident' => 'BedTemperature', 'name' => 'Bett Ist', 'type' => 2, 'profile' => '~Temperature'],
        ['ident' => 'BedTargetTemperature', 'name' => 'Bett Soll', 'type' => 2, 'profile' => '~Temperature'],
        ['ident' => 'ChamberTemperature', 'name' => 'Bauraum Temperatur', 'type' => 2, 'profile' => '~Temperature'],
        ['ident' => 'Layer', 'name' => 'Layer', 'type' => 1, 'profile' => ''],
        ['ident' => 'TotalLayers', 'name' => 'Layer Gesamt', 'type' => 1, 'profile' => ''],
        ['ident' => 'WifiSignal', 'name' => 'WLAN Signal', 'type' => 3, 'profile' => ''],
        ['ident' => 'PrintErrorCode', 'name' => 'Druck Fehlercode', 'type' => 1, 'profile' => ''],
        ['ident' => 'PrintErrorText', 'name' => 'Druck Fehlertext', 'type' => 3, 'profile' => '']
    ];

    private const ADVANCED_VARIABLES = [
        ['ident' => 'AmsTemperature', 'name' => 'AMS Temperatur', 'type' => 2, 'profile' => '~Temperature'],
        ['ident' => 'AmsHumidity', 'name' => 'AMS Feuchte', 'type' => 1, 'profile' => '~Humidity']
    ];

    public function Create(): void
    {
        parent::Create();

        $this->RegisterPropertyString('PrinterSerial', '');
        $this->RegisterPropertyString('MqttTopic', 'device/{SERIAL}/report');
        $this->RegisterPropertyBoolean('CreateStatusVariables', true);
        $this->RegisterPropertyBoolean('CreateAdvancedVariables', false);
        $this->RegisterPropertyBoolean('ShowAdvancedMetrics', true);
        $this->RegisterPropertyString('TileTitle', 'Bambu Drucker');
        $this->RegisterPropertyBoolean('ShowCamera', false);
        $this->RegisterPropertyBoolean('EnableControls', false);
        $this->RegisterPropertyInteger('PowerSwitch', 0);
        $this->RegisterAttributeInteger('WatchedPowerSwitch', 0);
        $this->RegisterPropertyString('Theme', 'symcon');
        $this->RegisterPropertyString('AccentColor', 'symcon');
        $this->RegisterPropertyString('ProgressRingSize', 'medium');
        $this->RegisterPropertyBoolean('ShowAmsFilaments', true);
        $this->RegisterPropertyBoolean('ShowAmsRemaining', true);
        $this->RegisterAttributeString('LastState', json_encode($this->emptyState(), JSON_UNESCAPED_UNICODE));
        $this->RegisterAttributeString('LastPayload', '');
        $this->RegisterAttributeString('PayloadBuffer', '');
        $this->RegisterAttributeInteger('LastPayloadTimestamp', 0);
        $this->RegisterAttributeInteger('LastConnectionOnline', 0);
        $this->RegisterTimer('CameraSetup', 0, 'BAMBU_SetupCamera($_IPS["TARGET"]);');
        $this->RegisterTimer('KeepAliveTimer', 0, 'BAMBU_MqttPing($_IPS["TARGET"]);');
        $this->RegisterTimer('ConnectionWatchdogTimer', 0, 'BAMBU_CheckConnection($_IPS["TARGET"]);');
    }

    public function ApplyChanges(): void
    {
        parent::ApplyChanges();

        $previous = $this->ReadAttributeInteger('WatchedPowerSwitch');
        $power = $this->ReadPropertyInteger('PowerSwitch');
        if ($previous > 0 && $previous !== $power) {
            $this->UnregisterMessage($previous, VM_UPDATE);
            $this->UnregisterReference($previous);
        }
        if ($power > 0 && IPS_VariableExists($power)) {
            $this->RegisterReference($power);
            $this->RegisterMessage($power, VM_UPDATE);
        }
        $this->WriteAttributeInteger('WatchedPowerSwitch', $power);

        // Symcon 9.1 introduced HTML tiles in fullscreen. Older kernels only support type 1 for HTML.
        $this->SetVisualizationType(version_compare(IPS_GetKernelVersion(), '9.1', '>=') ? 2 : 1);
        $this->SetReceiveDataFilter('');
        $this->SetBuffer('ControlSerial', $this->ReadPropertyBoolean('EnableControls') ? $this->configuredSerial() : '');
        $this->SetBuffer('InitialReportRequested', '0');
        $mqtt = IPS_GetInstance($this->InstanceID)['ConnectionID'];
        if ($mqtt > 0) {
            $this->RegisterMessage($mqtt, IM_CHANGESTATUS);
        }
        $this->MaintainStatusVariables();
        $this->syncStatusVariables($this->buildConnectionAwareState($this->getState()));
        $this->SetTimerInterval('KeepAliveTimer', 0);
        $this->SetTimerInterval('ConnectionWatchdogTimer', 30000);
        $this->SetTimerInterval('CameraSetup', @IPS_GetObjectIDByIdent('BambuCameraSocket', $this->InstanceID) ? 250 : 0);
    }

    public function MessageSink(int $TimeStamp, int $SenderID, int $Message, array $Data): void
    {
        if ($Message === VM_UPDATE && $SenderID === $this->ReadPropertyInteger('PowerSwitch')) {
            if ($this->powerState() === false) {
                $this->WriteAttributeInteger('LastPayloadTimestamp', 0);
                $this->SetBuffer('InitialReportRequested', '0');
                $this->CheckConnection();
            }
            $this->UpdateVisualizationValue(json_encode($this->buildPayload(), JSON_UNESCAPED_UNICODE));
            return;
        }
        if ($Message === IM_CHANGESTATUS && $SenderID === IPS_GetInstance($this->InstanceID)['ConnectionID']
            && ($Data[0] ?? 0) !== 102) {
            $this->SetBuffer('InitialReportRequested', '0');
        }
    }

    public function GetVisualizationTile(): string
    {
        $html = file_get_contents(__DIR__ . '/module.html');
        if ($html === false) {
            return '';
        }

        return str_replace(
            '%%INITIAL_DATA%%',
            json_encode($this->buildPayload(), JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT),
            $html
        );
    }

    private function processPayload(string $Payload): bool
    {
        $chunk = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', '', $Payload);
        if ($chunk === null || $chunk === '') {
            return false;
        }

        $buffer = $this->ReadAttributeString('PayloadBuffer') . $chunk;
        $json = $this->extractJson($buffer);
        if ($json === '') {
            $this->WriteAttributeString('PayloadBuffer', '');
            $this->SendDebug('Payload', 'Kein JSON-Anfang gefunden: ' . $this->formatPayloadPreview($chunk), 0);
            return false;
        }

        if (strlen($json) > 300000) {
            $this->WriteAttributeString('PayloadBuffer', '');
            $this->SendDebug('Payload', 'Buffer verworfen, zu gross', 0);
            return false;
        }

        $data = json_decode($json, true);
        if (!is_array($data)) {
            $this->WriteAttributeString('PayloadBuffer', $json);
            $this->SendDebug('Payload', 'JSON noch nicht vollstaendig: ' . json_last_error_msg(), 0);
            return false;
        }

        $pending = $this->GetBuffer('PendingCommand');
        $reply = $data['system'] ?? $data['print'] ?? $data['pushing'] ?? [];
        if ($pending !== '' && (string)($reply['sequence_id'] ?? '') === $pending && isset($reply['result'])) {
            $this->SetBuffer('PendingCommand', '');
            $success = strtolower((string)$reply['result']) === 'success';
            $reason = trim((string)($reply['reason'] ?? ''));
            $this->controlFeedback($success ? '' : 'Drucker: ' . ($reason !== '' ? $reason : (string)$reply['result']));
        }
        $before = $this->getState();
        $state = $this->parseState($data);
        $changed = $this->ReadAttributeInteger('LastConnectionOnline') !== 1
            || array_diff_key($state, ['updatedAt' => true]) != array_diff_key($before, ['updatedAt' => true]);
        $this->WriteAttributeString('PayloadBuffer', '');
        $this->WriteAttributeString('LastPayload', $json);
        $this->WriteAttributeString('LastState', json_encode($state, JSON_UNESCAPED_UNICODE));
        $this->WriteAttributeInteger('LastPayloadTimestamp', time());
        $this->WriteAttributeInteger('LastConnectionOnline', 1);
        if (!$changed) {
            return true;
        }

        $state = $this->buildConnectionAwareState($state);

        $this->syncStatusVariables($state);
        $this->UpdateVisualizationValue(json_encode($this->buildPayload(), JSON_UNESCAPED_UNICODE));
        $this->SendDebug(
            'Payload',
            sprintf(
                'Verarbeitet: %s, %d%%, %s',
                $state['statusLabel'],
                (int) $state['progress'],
                $state['printName'] !== '' ? $state['printName'] : 'Kein Druckauftrag'
            ),
            0
        );

        return true;
    }

    public function CheckConnection(): void
    {
        $state = $this->buildConnectionAwareState($this->getState());
        $online = (bool)($state['connectionOnline'] ?? false);
        $lastOnline = $this->ReadAttributeInteger('LastConnectionOnline') === 1;

        if ($online === $lastOnline) {
            return;
        }

        $this->WriteAttributeInteger('LastConnectionOnline', $online ? 1 : 0);
        $this->syncStatusVariables($state);
        $this->UpdateVisualizationValue(json_encode($this->buildPayload(), JSON_UNESCAPED_UNICODE));
        $this->SendDebug('Verbindung', $online ? 'Online' : 'Offline', 0);
    }

    public function ReceiveData(string $JSONString): string
    {
        $data = json_decode($JSONString, true);
        if (!is_array($data)) {
            $this->SendDebug('ReceiveData', 'Ungueltiges Datenpaket', 0);
            return '';
        }

        if (array_key_exists('Payload', $data)) {
            $payload = (string)$data['Payload'];

            $payload = $this->normalizeMqttPayload($payload);
            $topic = (string)($data['Topic'] ?? '');
            if ($this->ReadPropertyBoolean('EnableControls')) {
                if (!preg_match('~^device/([a-zA-Z0-9_-]+)/report$~D', $topic, $match)) {
                    return '';
                }
                $serial = $this->GetBuffer('ControlSerial');
                // Never route a command to a different printer on a wildcard subscription.
                $this->SetBuffer('ControlSerial', $serial === '' || $serial === $match[1] ? $match[1] : '!');
            }
            $wasOnline = $this->ReadAttributeInteger('LastConnectionOnline') === 1;
            if ($this->processPayload($payload)) {
                $this->requestMissingPrintData((string)($data['Topic'] ?? ''), $wasOnline);
            }
            return '';
        }

        return '';
    }

    private function publishPrinterRequest(string $serial, array $body): mixed
    {
        // IPSModuleStrict: only the MQTT Payload is binary (hex). The envelope remains JSON.
        return $this->SendDataToParent(json_encode([
            'DataID' => '{043EA491-0325-4ADD-8FC2-A30C8EEB4D3F}',
            'PacketType' => 3,
            'QualityOfService' => 0,
            'Retain' => false,
            'Topic' => 'device/' . $serial . '/request',
            'Payload' => bin2hex(json_encode($body, JSON_THROW_ON_ERROR))
        ], JSON_THROW_ON_ERROR));
    }

    private function requestMissingPrintData(string $topic, bool $wasOnline): void
    {
        if (preg_match('~^device/([a-zA-Z0-9_-]+)/report$~D', $topic, $match) !== 1) {
            return;
        }

        // Incremental reports may omit all unchanged job metadata after connecting.
        if ($wasOnline && $this->GetBuffer('InitialReportRequested') === '1') {
            return;
        }
        // Bootstrap once per connection. All subsequent changes come from MQTT reports.
        $this->SetBuffer('InitialReportRequested', '1');
        try {
            $this->publishPrinterRequest($match[1], ['pushing' => ['sequence_id' => '0', 'command' => 'pushall']]);
        } catch (Throwable $e) {
            $this->SendDebug('MQTT', 'Statusabfrage fehlgeschlagen: ' . $e->getMessage(), 0);
        }
    }

    private function directCameraEnabled(): bool
    {
        return $this->ReadPropertyBoolean('ShowCamera');
    }

    // Retire only the port-6000 child from the previous camera implementation.
    public function SetupCamera(): void
    {
        $this->SetTimerInterval('CameraSetup', 0);
        $socket = @IPS_GetObjectIDByIdent('BambuCameraSocket', $this->InstanceID);
        if (!$socket || !IPS_InstanceExists($socket)
            || IPS_GetInstance($socket)['ModuleInfo']['ModuleID'] !== '{3CFF0FD9-E306-41DB-9B5A-9D06D38576C3}'
            || IPS_GetProperty($socket, 'Port') !== 6000 || !IPS_GetProperty($socket, 'Open')) {
            return;
        }
        $mqtt = IPS_GetInstance($this->InstanceID)['ConnectionID'];
        if ($mqtt && IPS_GetInstance($mqtt)['ConnectionID'] === $socket) {
            return;
        }
        IPS_SetProperty($socket, 'Open', false);
        IPS_ApplyChanges($socket);
    }

    private function sendCameraFrame(): void
    {
        if (!$this->directCameraEnabled() || $this->powerState() === false) {
            return;
        }
        $lock = 'BambuCamera_' . $this->InstanceID;
        if (!IPS_SemaphoreEnter($lock, 1)) {
            return;
        }
        try {
            if (microtime(true) - (float)$this->GetBuffer('LastCameraQuery') < 1.8) {
                return;
            }
            $this->SetBuffer('LastCameraQuery', (string)microtime(true));
            try {
                $result = ['cameraFrame' => base64_encode($this->readCameraJpeg())];
            } catch (Throwable $error) {
                $result = ['cameraFrame' => '', 'cameraError' => $error instanceof RuntimeException
                    ? $error->getMessage() : 'Kamerazugriff in Symcon nicht verfügbar'];
            }
            $this->UpdateVisualizationValue(json_encode($result, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES));
        } finally {
            IPS_SemaphoreLeave($lock);
        }
    }

    private function readCameraJpeg(): string
    {
        $mqtt = IPS_GetInstance($this->InstanceID)['ConnectionID'];
        $socket = $mqtt > 0 ? IPS_GetInstance($mqtt)['ConnectionID'] : 0;
        if (!$socket) {
            throw new RuntimeException('MQTT-Verbindung fehlt');
        }
        $host = trim(IPS_GetProperty($socket, 'Host'));
        $topics = json_decode(IPS_GetProperty($mqtt, 'Subscriptions'), true);
        if (!is_array($topics) || count($topics) !== 1
            || !preg_match('~^device/([a-zA-Z0-9_-]+)/report$~D', $topics[0]['Topic'] ?? '', $match)) {
            throw new RuntimeException('Drucker im MQTT-Abo nicht eindeutig');
        }
        if (!filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)
            && !filter_var($host, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME)) {
            throw new RuntimeException('Ungültiger Drucker-Host');
        }
        if (!function_exists('stream_socket_client') || !in_array('tls', stream_get_transports(), true)) {
            throw new RuntimeException('PHP-TLS in Symcon nicht verfügbar');
        }
        $context = stream_context_create(['ssl' => [
            'verify_peer' => true, 'verify_peer_name' => true, 'peer_name' => $match[1],
            'cafile' => __DIR__ . '/bbl-ca.pem'
        ]]);
        $stream = @stream_socket_client('tls://' . $host . ':6000', $errno, $reason, 3, STREAM_CLIENT_CONNECT, $context);
        if (!$stream) {
            throw new RuntimeException('Kamera nicht erreichbar oder Zertifikat ungültig');
        }
        try {
            stream_set_timeout($stream, 3);
            $code = IPS_GetProperty($mqtt, 'Password');
            if ($code === '' || strlen($code) > 32) {
                throw new RuntimeException('LAN-Zugangscode im MQTT-Client prüfen');
            }
            $packet = pack('V4a32a32', 0x40, 0x3000, 0, 0, 'bblp', $code);
            if (@fwrite($stream, $packet) !== 80) {
                throw new RuntimeException('Kameraanmeldung fehlgeschlagen');
            }
            $deadline = microtime(true) + 4;
            $read = static function (int $length) use ($stream, $deadline): string {
                $bytes = '';
                while (strlen($bytes) < $length) {
                    $part = @fread($stream, min(16384, $length - strlen($bytes)));
                    if ($part === false || $part === '' || microtime(true) > $deadline) {
                        throw new RuntimeException('Kein Kamerabild empfangen');
                    }
                    $bytes .= $part;
                }
                return $bytes;
            };
            $size = unpack('Vsize', $read(16))['size'];
            if ($size < 4 || $size > 1048576) {
                throw new RuntimeException('Ungültige Bildgröße');
            }
            $jpeg = $read($size);
            if (substr($jpeg, 0, 2) !== "\xFF\xD8" || substr($jpeg, -2) !== "\xFF\xD9") {
                throw new RuntimeException('Ungültiges Kamerabild');
            }
            return $jpeg;
        } finally {
            fclose($stream);
        }
    }

    private function configuredSerial(): string
    {
        $mqtt = IPS_GetInstance($this->InstanceID)['ConnectionID'];
        if (!$mqtt) {
            return '';
        }
        $topics = json_decode(IPS_GetProperty($mqtt, 'Subscriptions'), true);
        if (!is_array($topics) || count($topics) !== 1
            || !preg_match('~^device/([a-zA-Z0-9_-]+)/report$~D', $topics[0]['Topic'] ?? '', $match)) {
            return '';
        }
        return $match[1];
    }

    private function controlFeedback(string $message): void
    {
        $this->SendDebug('Steuerung', $message, 0);
        $this->UpdateVisualizationValue(json_encode(['controlFeedback' => $message], JSON_THROW_ON_ERROR));
    }

    private function powerState(): ?bool
    {
        $id = $this->ReadPropertyInteger('PowerSwitch');
        if ($id <= 0 || !IPS_VariableExists($id) || IPS_GetVariable($id)['VariableType'] !== 0 || !HasAction($id)) {
            return null;
        }
        return GetValueBoolean($id);
    }

    private function canPowerOff(array $state): bool
    {
        return $state['connectionOnline'] && $this->HasActiveParent()
            && in_array(strtoupper($state['status']), ['IDLE', 'FINISH', 'FINISHED'], true);
    }

    private function powerError(string $message): void
    {
        $this->UpdateVisualizationValue(json_encode(['powerError' => $message], JSON_THROW_ON_ERROR));
    }

    private function switchPower(mixed $command): void
    {
        $on = $this->powerState();
        if ($on === null || !in_array($command, ['on', 'offConfirmed'], true)) {
            return;
        }
        $target = $command === 'on';
        if ($target === $on) {
            $this->UpdateVisualizationValue(json_encode($this->buildPayload(), JSON_UNESCAPED_UNICODE));
            return;
        }
        if (!$target && !$this->canPowerOff($this->buildConnectionAwareState($this->getState()))) {
            $this->powerError('Ausschalten nur bei Bereit oder Fertig');
            return;
        }
        try {
            if (!RequestAction($this->ReadPropertyInteger('PowerSwitch'), $target)) {
                $this->powerError('Steckdose konnte nicht geschaltet werden');
            }
        } catch (Throwable $error) {
            $this->powerError('Schaltaktion fehlgeschlagen');
        }
    }

    public function RequestAction(string $Ident, mixed $Value): void
    {
        if ($Ident === 'PrinterPower') {
            $this->switchPower($Value);
            return;
        }
        if ($Ident === 'CameraFrame') {
            $this->sendCameraFrame();
            return;
        }
        if ($Ident !== 'PrinterCommand' || !$this->ReadPropertyBoolean('EnableControls') || !is_string($Value)) {
            return;
        }
        $serial = $this->GetBuffer('ControlSerial');
        $state = $this->buildConnectionAwareState($this->getState());
        if (!$state['connectionOnline'] || !$this->HasActiveParent()) {
            $this->controlFeedback('Drucker oder MQTT-Client offline');
            return;
        }
        if ($serial === '' || $serial !== $this->configuredSerial()) {
            $this->controlFeedback('Drucker im MQTT-Abo nicht eindeutig');
            return;
        }
        $status = strtoupper($state['status']);
        $paused = in_array($status, ['PAUSE', 'PAUSED'], true);
        $sequence = (string)random_int(1, 32767);
        if (in_array($Value, ['lightOn', 'lightOff'], true)) {
            $body = ['system' => [
                'sequence_id' => $sequence, 'command' => 'ledctrl', 'led_node' => 'chamber_light',
                'led_mode' => $Value === 'lightOn' ? 'on' : 'off',
                'led_on_time' => 500, 'led_off_time' => 500, 'loop_times' => 0, 'interval_time' => 0
            ]];
        } elseif (($Value === 'pause' && $status === 'RUNNING') || ($Value === 'resume' && $paused)
            || ($Value === 'stopConfirmed' && ($paused || $status === 'RUNNING'))) {
            $body = ['print' => [
                'sequence_id' => $sequence, 'command' => $Value === 'stopConfirmed' ? 'stop' : $Value, 'param' => ''
            ]];
        } else {
            $this->controlFeedback('Aktion im aktuellen Druckstatus nicht möglich');
            return;
        }
        try {
            $this->SetBuffer('PendingCommand', $sequence);
            $result = $this->publishPrinterRequest($serial, $body);
            if ($result === false) {
                $this->controlFeedback('MQTT-Versand fehlgeschlagen');
            } elseif (!in_array($Value, ['lightOn', 'lightOff'], true) && $this->GetBuffer('PendingCommand') === $sequence) {
                $this->controlFeedback('');
            }
        } catch (Throwable $error) {
            $this->controlFeedback('MQTT-Versand fehlgeschlagen');
        }
    }

    public function ConnectMqtt(): bool
    {
        $this->SendDebug('MQTT', 'MQTT wird ueber die verbundene MQTT-Client-Instanz verwaltet.', 0);
        return false;
    }

    public function SubscribeMqtt(): bool
    {
        $this->SendDebug('MQTT', 'Subscriptions werden in der verbundenen MQTT-Client-Instanz verwaltet.', 0);
        return false;
    }

    public function MqttPing(): void
    {
        // Legacy timer target kept as no-op for existing beta instances.
    }

    public function MaintainStatusVariables(): void
    {
        $statusEnabled = $this->ReadPropertyBoolean('CreateStatusVariables');
        foreach (self::STATUS_VARIABLES as $index => $variable) {
            $this->MaintainVariable(
                $variable['ident'],
                $variable['name'],
                $variable['type'],
                $variable['profile'],
                $index + 1,
                $statusEnabled
            );
        }

        $advancedEnabled = $this->ReadPropertyBoolean('CreateAdvancedVariables');
        foreach (self::ADVANCED_VARIABLES as $index => $variable) {
            $this->MaintainVariable(
                $variable['ident'],
                $variable['name'],
                $variable['type'],
                $variable['profile'],
                count(self::STATUS_VARIABLES) + $index + 1,
                $advancedEnabled
            );
        }

        $this->MaintainVariable('AmsHumidityLevel', 'AMS Feuchtestufe', 1, '', 0, false);
    }

    private function buildPayload(): array
    {
        $state = $this->buildConnectionAwareState($this->getState());

        $power = $this->powerState();
        return [
            'title' => $this->ReadPropertyString('TileTitle'),
            'power' => $power,
            'startupSeconds' => $power === true
                ? max(0, min(90, IPS_GetVariable($this->ReadPropertyInteger('PowerSwitch'))['VariableChanged'] + 90 - time()))
                : 0,
            'canPowerOff' => $power === true && $this->canPowerOff($state),
            'directCamera' => $power !== false && $this->directCameraEnabled(),
            'controls' => $this->ReadPropertyBoolean('EnableControls'),
            'controlReady' => !in_array($this->GetBuffer('ControlSerial'), ['', '!'], true),
            'theme' => $this->ReadPropertyString('Theme'),
            'accent' => $this->ReadPropertyString('AccentColor'),
            'ringSize' => $this->ReadPropertyString('ProgressRingSize'),
            'showAdvancedMetrics' => $this->ReadPropertyBoolean('ShowAdvancedMetrics'),
            'showAmsClimate' => $this->ReadPropertyBoolean('CreateAdvancedVariables') || $this->ReadPropertyBoolean('ShowAmsFilaments'),
            'showAmsFilaments' => $this->ReadPropertyBoolean('ShowAmsFilaments'),
            'showAmsRemaining' => $this->ReadPropertyBoolean('ShowAmsRemaining'),
            'printer' => $state,
            'metrics' => $this->buildMetrics($state),
            'details' => $this->buildDetails($state)
        ];
    }

    private function formatPayloadPreview(string $payload): string
    {
        $text = trim(preg_replace('/\s+/', ' ', $payload) ?? '');
        if ($text !== '') {
            if (strlen($text) > 120) {
                $text = substr($text, 0, 120) . '...';
            }

            return $text;
        }

        return 'HEX ' . strtoupper(substr(bin2hex($payload), 0, 120));
    }

    private function normalizeMqttPayload(string $payload): string
    {
        $trimmed = trim($payload);
        if ($trimmed !== '' && (strlen($trimmed) % 2) === 0 && ctype_xdigit($trimmed)) {
            $decoded = hex2bin($trimmed);
            if ($decoded !== false) {
                return $decoded;
            }
        }

        return $payload;
    }

    private function buildMetrics(array $state): array
    {
        return [
            'primary' => [
                $this->metric('Nozzle', $this->formatTemperature($state['nozzleTemperature']), $this->formatTemperature($state['nozzleTargetTemperature']), 'temperature'),
                $this->metric('Bett', $this->formatTemperature($state['bedTemperature']), $this->formatTemperature($state['bedTargetTemperature']), 'bed'),
                $this->metric('Restzeit', $state['remainingText'], '', 'time'),
                $this->metric('Layer', $this->formatLayer($state), '', 'layer')
            ],
            'secondary' => [
                $this->metric('Bauraum', $this->formatTemperature($state['chamberTemperature']), '', 'chamber'),
                $this->metric('WLAN', $state['wifiSignal'], '', 'wifi'),
                $this->metric('AMS Temp', $this->formatTemperature($state['amsTemperature']), '', 'ams'),
                $this->metric('AMS Feuchte', $this->formatPercent($state['amsHumidity']), '', 'humidity'),
                $this->metric('Fehler', $state['errorText'], '', 'error')
            ]
        ];
    }

    private function metric(string $label, string $value, string $target, string $kind): array
    {
        return [
            'label' => $label,
            'value' => $value,
            'target' => $target,
            'kind' => $kind
        ];
    }

    private function buildDetails(array $state): array
    {
        return [
            'amsFilaments' => $state['amsFilaments']
        ];
    }

    private function parseState(array $data): array
    {
        $print = is_array($data['print'] ?? null) ? $data['print'] : $data;
        $state = array_replace($this->emptyState(), $this->getState());
        $state['updatedAt'] = date('c');
        $lights = $print['lights_report'] ?? [];
        foreach (is_array($lights) ? $lights : [] as $light) {
            if (($light['node'] ?? '') === 'chamber_light' && in_array($light['mode'] ?? '', ['on', 'off'], true)) {
                $state['chamberLight'] = $light['mode'];
                $state['lightReportAt'] = microtime(true);
                break;
            }
        }

        $status = $this->stringValue($print, ['gcode_state', 'print_status']);
        if ($status !== '') {
            $state['status'] = $status;
            $state['statusLabel'] = $this->statusLabel($status);
        }

        $printName = $this->stringValue($print, ['subtask_name', 'project_name', 'gcode_file']);
        if ($printName !== '') {
            $state['printName'] = $printName;
        } elseif ($status !== '' && in_array(strtoupper($status), ['IDLE', 'FINISH', 'FINISHED'], true)) {
            $state['printName'] = '';
        }

        $progress = $this->numericValueOrNull($print, ['mc_percent', 'percent']);
        if ($progress !== null) {
            $state['progress'] = max(0, min(100, (int)$progress));
        }

        $remainingMinutes = $this->numericValueOrNull($print, ['mc_remaining_time', 'remain_time']);
        if ($remainingMinutes !== null) {
            $state['remainingMinutes'] = (int)$remainingMinutes;
            $state['remainingText'] = $this->formatRemaining((int)$remainingMinutes);
        }

        $layer = $this->firstNumericOrNull([
            $print['layer_num'] ?? null,
            $print['3D']['layer_num'] ?? null
        ]);
        if ($layer !== null) {
            $state['layer'] = (int)$layer;
        }

        $totalLayers = $this->firstNumericOrNull([
            $print['total_layer_num'] ?? null,
            $print['3D']['total_layer_num'] ?? null
        ]);
        if ($totalLayers !== null) {
            $state['totalLayers'] = (int)$totalLayers;
        }

        foreach ([
            'nozzleTemperature' => ['nozzle_temper'],
            'nozzleTargetTemperature' => ['nozzle_target_temper'],
            'bedTemperature' => ['bed_temper'],
            'bedTargetTemperature' => ['bed_target_temper']
        ] as $stateKey => $keys) {
            $value = $this->numericValueOrNull($print, $keys);
            if ($value !== null) {
                $state[$stateKey] = (float)$value;
            }
        }

        $chamberTemperature = $this->firstNumericOrNull([
            $print['chamber_temper'] ?? null,
            $print['device']['ctc']['info']['temp'] ?? null
        ]);
        if ($chamberTemperature !== null) {
            $state['chamberTemperature'] = (float)$chamberTemperature;
        }

        $wifiSignal = $this->stringValue($print, ['wifi_signal']);
        if ($wifiSignal !== '') {
            $state['wifiSignal'] = $wifiSignal;
        }

        $printError = $this->numericValueOrNull($print, ['print_error']);
        if ($printError !== null) {
            $state['errorCode'] = (int)$printError;
            $state['errorText'] = (int)$printError === 0 ? 'Kein Fehler' : 'Fehler ' . (int)$printError;
        }

        $amsTemperature = $this->firstNumericOrNull([
            $print['ams']['ams'][0]['temp'] ?? null
        ]);
        if ($amsTemperature !== null) {
            $state['amsTemperature'] = (float)$amsTemperature;
        }

        $amsHumidity = $this->firstNumericOrNull([
            $print['ams']['ams'][0]['humidity_raw'] ?? null
        ]);
        if ($amsHumidity !== null) {
            $state['amsHumidity'] = (float)$amsHumidity;
        }

        $amsFilaments = $this->parseAmsFilaments($print);
        if ($amsFilaments !== []) {
            $state['amsFilaments'] = $amsFilaments;
        }

        return $state;
    }

    private function syncStatusVariables(array $state): void
    {
        $statusEnabled = $this->ReadPropertyBoolean('CreateStatusVariables');
        $advancedEnabled = $this->ReadPropertyBoolean('CreateAdvancedVariables');

        if (!$statusEnabled && !$advancedEnabled) {
            return;
        }

        $values = [];

        if ($statusEnabled) {
            $values = [
            'PrinterStatus' => $state['statusLabel'],
            'PrintName' => $state['printName'],
            'Progress' => $state['progress'],
            'RemainingMinutes' => $state['remainingMinutes'],
            'RemainingText' => $state['remainingText'],
            'NozzleTemperature' => $state['nozzleTemperature'],
            'NozzleTargetTemperature' => $state['nozzleTargetTemperature'],
            'BedTemperature' => $state['bedTemperature'],
            'BedTargetTemperature' => $state['bedTargetTemperature'],
            'ChamberTemperature' => $state['chamberTemperature'],
            'Layer' => $state['layer'],
            'TotalLayers' => $state['totalLayers'],
            'WifiSignal' => $state['wifiSignal'],
            'PrintErrorCode' => $state['errorCode'],
            'PrintErrorText' => $state['errorText']
            ];
        }

        if ($advancedEnabled) {
            $values += [
                'AmsTemperature' => $state['amsTemperature'],
                'AmsHumidity' => (int) $state['amsHumidity']
            ];
        }

        foreach ($values as $ident => $value) {
            $this->writeChanged($ident, $value);
        }

        $this->syncAmsFilamentVariables($state, $advancedEnabled);
    }

    private function writeChanged(string $ident, mixed $value): void
    {
        $id = @IPS_GetObjectIDByIdent($ident, $this->InstanceID);
        if ($id && GetValue($id) !== $value) {
            $this->SetValue($ident, $value);
        }
    }

    private function syncAmsFilamentVariables(array $state, bool $enabled): void
    {
        $filaments = is_array($state['amsFilaments'] ?? null) ? $state['amsFilaments'] : [];
        if (!$enabled && $filaments === []) {
            $this->disableKnownAmsFilamentVariables();
            return;
        }

        $basePosition = count(self::STATUS_VARIABLES) + count(self::ADVANCED_VARIABLES) + 1;

        foreach ($filaments as $index => $filament) {
            if (!is_array($filament)) {
                continue;
            }

            $slot = $this->sanitizeIdentPart((string)($filament['slot'] ?? (string)($index + 1)));
            $position = $basePosition + ($index * 3);

            $materialIdent = 'AmsFilament' . $slot . 'Material';
            $colorIdent = 'AmsFilament' . $slot . 'Color';
            $remainingIdent = 'AmsFilament' . $slot . 'Remaining';

            $this->MaintainVariable($materialIdent, 'AMS Slot ' . ($filament['slot'] ?? $index + 1) . ' Material', 3, '', $position, $enabled);
            $this->MaintainVariable($colorIdent, 'AMS Slot ' . ($filament['slot'] ?? $index + 1) . ' Farbe', 3, '', $position + 1, $enabled);
            $this->MaintainVariable($remainingIdent, 'AMS Slot ' . ($filament['slot'] ?? $index + 1) . ' Rest', 1, '~Intensity.100', $position + 2, $enabled);

            if (!$enabled) {
                continue;
            }

            $this->writeChanged($materialIdent, (string)($filament['name'] ?? 'Unbekannt'));
            $this->writeChanged($colorIdent, $this->colorToSymconRgbValue((string)($filament['color'] ?? '')));
            $this->writeChanged($remainingIdent, (int)round((float)($filament['remaining'] ?? 0)));
        }
    }

    private function disableKnownAmsFilamentVariables(): void
    {
        $children = IPS_GetChildrenIDs($this->InstanceID);
        foreach ($children as $childID) {
            $object = IPS_GetObject($childID);
            $ident = (string)($object['ObjectIdent'] ?? '');
            if (preg_match('/^AmsFilament.+(Material|Color|Remaining)$/', $ident) !== 1) {
                continue;
            }

            @IPS_DeleteVariable($childID);
        }
    }

    private function getState(): array
    {
        $state = json_decode($this->ReadAttributeString('LastState'), true);
        return is_array($state) ? array_replace($this->emptyState(), $state) : $this->emptyState();
    }

    private function buildConnectionAwareState(array $state): array
    {
        $lastPayloadTimestamp = $this->ReadAttributeInteger('LastPayloadTimestamp');
        $online = $lastPayloadTimestamp > 0 && (time() - $lastPayloadTimestamp) <= self::OFFLINE_TIMEOUT_SECONDS;

        $state['connectionOnline'] = $online;
        if (!$online) {
            $state['status'] = 'OFFLINE';
            $state['statusLabel'] = 'Offline';
        }

        return $state;
    }

    private function emptyState(): array
    {
        return [
            'updatedAt' => '',
            'connectionOnline' => false,
            'status' => '',
            'statusLabel' => 'Unbekannt',
            'chamberLight' => '',
            'lightReportAt' => 0,
            'printName' => 'Kein Druckauftrag',
            'progress' => 0,
            'remainingMinutes' => 0,
            'remainingText' => '--:-- h',
            'layer' => 0,
            'totalLayers' => 0,
            'nozzleTemperature' => 0.0,
            'nozzleTargetTemperature' => 0.0,
            'bedTemperature' => 0.0,
            'bedTargetTemperature' => 0.0,
            'chamberTemperature' => 0.0,
            'wifiSignal' => '',
            'errorCode' => 0,
            'errorText' => 'Kein Fehler',
            'amsTemperature' => 0.0,
            'amsHumidity' => 0.0,
            'amsFilaments' => []
        ];
    }

    private function parseAmsFilaments(array $print): array
    {
        $units = $print['ams']['ams'] ?? [];
        if (!is_array($units)) {
            return [];
        }

        $filaments = [];
        foreach ($units as $unitIndex => $unit) {
            if (!is_array($unit)) {
                continue;
            }

            $trays = $unit['tray'] ?? $unit['trays'] ?? [];
            if (!is_array($trays)) {
                continue;
            }

            foreach ($trays as $trayIndex => $tray) {
                if (!is_array($tray)) {
                    continue;
                }

                $name = $this->firstString([
                    $tray['tray_type'] ?? null,
                    $tray['filament_type'] ?? null,
                    $tray['tray_sub_brands'] ?? null,
                    $tray['name'] ?? null
                ]);

                $color = $this->normalizeColor($this->firstString([
                    $tray['tray_color'] ?? null,
                    $tray['color'] ?? null
                ]));

                $remaining = $this->firstNumericOrNull([
                    $tray['remain'] ?? null,
                    $tray['remaining'] ?? null,
                    $tray['tray_remaining'] ?? null,
                    $tray['tray_percent'] ?? null,
                    $tray['remaining_percent'] ?? null,
                    $tray['percent'] ?? null
                ]);

                if ($name === '' && $remaining === null && $color === '') {
                    continue;
                }

                $slot = $this->firstString([
                    $tray['id'] ?? null,
                    $tray['tray_id'] ?? null,
                    $tray['slot'] ?? null
                ]);

                if ($slot === '') {
                    $slot = ((int) $unitIndex + 1) . '.' . ((int) $trayIndex + 1);
                }

                $filaments[] = [
                    'slot' => $slot,
                    'name' => $name !== '' ? $name : 'Unbekannt',
                    'color' => $color !== '' ? $color : '#d8e1e8',
                    'remaining' => $remaining
                ];
            }
        }

        return $filaments;
    }

    private function extractJson(string $payload): string
    {
        $position = strpos($payload, '{');
        return $position === false ? '' : substr($payload, $position);
    }

    private function stringValue(array $data, array $keys): string
    {
        foreach ($keys as $key) {
            if (isset($data[$key]) && is_scalar($data[$key])) {
                $value = trim((string) $data[$key]);
                if ($value !== '') {
                    return $value;
                }
            }
        }

        return '';
    }

    private function intValue(array $data, array $keys): int
    {
        foreach ($keys as $key) {
            if (isset($data[$key]) && is_numeric($data[$key])) {
                return (int) $data[$key];
            }
        }

        return 0;
    }

    private function floatValue(array $data, array $keys): float
    {
        foreach ($keys as $key) {
            if (isset($data[$key]) && is_numeric($data[$key])) {
                return (float) $data[$key];
            }
        }

        return 0.0;
    }

    private function numericValueOrNull(array $data, array $keys): ?float
    {
        foreach ($keys as $key) {
            if (isset($data[$key]) && is_numeric($data[$key])) {
                return (float)$data[$key];
            }
        }

        return null;
    }

    private function firstNumeric(array $values): float
    {
        foreach ($values as $value) {
            if (is_numeric($value)) {
                return (float) $value;
            }
        }

        return 0.0;
    }

    private function firstNumericOrNull(array $values): ?float
    {
        foreach ($values as $value) {
            if (is_numeric($value)) {
                return (float) $value;
            }
        }

        return null;
    }

    private function firstString(array $values): string
    {
        foreach ($values as $value) {
            if (is_scalar($value) && trim((string) $value) !== '') {
                return trim((string) $value);
            }
        }

        return '';
    }

    private function sanitizeIdentPart(string $value): string
    {
        $ident = preg_replace('/[^A-Za-z0-9_]/', '_', $value);
        if ($ident === null || $ident === '') {
            return 'Unknown';
        }

        return $ident;
    }

    private function normalizeColor(string $value): string
    {
        $color = ltrim(trim($value), '#');
        if ($color === '') {
            return '';
        }

        if (preg_match('/^[0-9a-fA-F]{6}$/', $color) === 1) {
            return '#' . $color;
        }

        if (preg_match('/^[0-9a-fA-F]{8}$/', $color) === 1) {
            return '#' . substr($color, 0, 6);
        }

        return '';
    }

    private function colorToSymconRgbValue(string $value): string
    {
        $color = $this->normalizeColor($value);
        if ($color === '') {
            return '';
        }

        return json_encode([
            'r' => hexdec(substr($color, 1, 2)),
            'g' => hexdec(substr($color, 3, 2)),
            'b' => hexdec(substr($color, 5, 2))
        ]);
    }

    private function statusLabel(string $status): string
    {
        return match (strtoupper($status)) {
            'RUNNING', 'PREPARE', 'SLICING', 'PAUSE_RESUME' => 'Druckt',
            'PAUSE', 'PAUSED' => 'Pausiert',
            'FINISH', 'FINISHED' => 'Fertig',
            'FAILED', 'ERROR' => 'Fehler',
            'IDLE' => 'Bereit',
            default => $status !== '' ? $status : 'Unbekannt'
        };
    }

    private function formatRemaining(int $minutes): string
    {
        if ($minutes <= 0) {
            return '--:-- h';
        }

        return sprintf('%02d:%02d h', intdiv($minutes, 60), $minutes % 60);
    }

    private function formatTemperature(float $value): string
    {
        return $value > 0 ? sprintf('%.1f °C', $value) : '-- °C';
    }

    private function formatPercent(float $value): string
    {
        return $value > 0 ? sprintf('%.0f %%', $value) : '-- %';
    }

    private function formatNumeric(float $value): string
    {
        return $value > 0 ? sprintf('%.0f', $value) : '--';
    }

    private function formatLayer(array $state): string
    {
        if ((int) $state['totalLayers'] > 0) {
            return sprintf('%d / %d', (int) $state['layer'], (int) $state['totalLayers']);
        }

        return (int) $state['layer'] > 0 ? (string) $state['layer'] : '--';
    }
}
