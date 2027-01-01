<?php

declare(strict_types=1);

class BambuCamera extends IPSModuleStrict
{
    public function Create(): void
    {
        parent::Create();
        $this->RegisterTimer('StreamWatch', 0, 'BCAM_Watch($_IPS["TARGET"]);');
    }

    public function ApplyChanges(): void
    {
        parent::ApplyChanges();
        $socket = IPS_GetInstance($this->InstanceID)['ConnectionID'];
        if ($socket > 0) {
            $this->RegisterMessage($socket, IM_CHANGESTATUS);
        }
        $this->SetTimerInterval('StreamWatch', 1000);
    }

    public function MessageSink(int $TimeStamp, int $SenderID, int $Message, array $Data): void
    {
        if ($Message === IM_CHANGESTATUS && $SenderID === IPS_GetInstance($this->InstanceID)['ConnectionID']) {
            if (($Data[0] ?? 0) !== 102) {
                $this->SetBuffer('Login', '');
                $this->SetBuffer('Partial', '');
            }
            $this->SetTimerInterval('StreamWatch', 250);
        }
    }

    private function owner(): int
    {
        $owner = IPS_GetParent($this->InstanceID);
        if (!IPS_InstanceExists($owner) || IPS_GetInstance($owner)['ModuleInfo']['ModuleID'] !== '{FD8BCB42-D6F5-491F-A778-AE6D75F65E6E}'
            || IPS_GetObject($this->InstanceID)['ObjectIdent'] !== 'BambuCameraReceiver') {
            return 0;
        }
        return $owner;
    }

    public function Watch(): void
    {
        $this->SetTimerInterval('StreamWatch', 0);
        $owner = $this->owner();
        $socket = IPS_GetInstance($this->InstanceID)['ConnectionID'];
        if (!$owner || !$socket || IPS_GetParent($socket) !== $owner
            || IPS_GetObject($socket)['ObjectIdent'] !== 'BambuCameraSocket'
            || IPS_GetInstance($socket)['ModuleInfo']['ModuleID'] !== '{3CFF0FD9-E306-41DB-9B5A-9D06D38576C3}'
            || !IPS_GetProperty($socket, 'Open')) {
            return;
        }
        if (!IPS_GetProperty($owner, 'ShowCamera') || trim(IPS_GetProperty($owner, 'CameraUrl')) !== '') {
            return;
        }
        if (!$this->HasActiveParent()) {
            $this->SetBuffer('Login', '');
            $this->SetBuffer('Partial', '');
            BAMBU_CameraData($owner, $this->InstanceID, '', 'Kamera nicht verbunden');
            $this->SetTimerInterval('StreamWatch', 15000);
            return;
        }
        if ($this->GetBuffer('Login') !== '') {
            if (time() - (int)$this->GetBuffer('LastImage') >= 15) {
                $this->SetBuffer('Login', '');
                BAMBU_CameraData($owner, $this->InstanceID, '', 'Kameraverbindung wird erneuert');
                BAMBU_RestartCamera($owner, $this->InstanceID);
                return;
            }
        } else {
            $mqtt = IPS_GetInstance($owner)['ConnectionID'];
            $io = $mqtt ? IPS_GetInstance($mqtt)['ConnectionID'] : 0;
            if (!$io || IPS_GetProperty($socket, 'Host') !== IPS_GetProperty($io, 'Host')
                || IPS_GetProperty($socket, 'Port') !== 6000 || !IPS_GetProperty($socket, 'UseSSL')
                || !IPS_GetProperty($socket, 'VerifyPeer')
                || base64_decode(IPS_GetProperty($socket, 'CertificateAuthority'), true) !== file_get_contents(__DIR__ . '/../BambuConnect/bbl-ca.pem')) {
                BAMBU_CameraData($owner, $this->InstanceID, '', 'TLS-Konfiguration prüfen');
                return;
            }
            $code = IPS_GetProperty($mqtt, 'Password');
            if ($code === '' || strlen($code) > 32) {
                BAMBU_CameraData($owner, $this->InstanceID, '', 'LAN-Zugangscode prüfen');
                return;
            }
            $this->SetBuffer('Partial', '');
            $this->SetBuffer('Login', '1');
            $this->SetBuffer('LastImage', (string)time());
            $this->SetTimerInterval('StreamWatch', 15000);
            $this->SendDataToParent(json_encode([
                'DataID' => '{79827379-F36E-4ADA-8A95-5F8D1DC92FA9}',
                'Buffer' => bin2hex(pack('V4a32a32', 0x40, 0x3000, 0, 0, 'bblp', $code))
            ], JSON_THROW_ON_ERROR));
            return;
        }
        $this->SetTimerInterval('StreamWatch', 15000);
    }

    public function ReceiveData(string $JSONString): string
    {
        $owner = $this->owner();
        if (!$owner || $this->GetBuffer('Login') === '') {
            return '';
        }
        $hex = json_decode($JSONString, true)['Buffer'] ?? '';
        if (!is_string($hex) || $hex === '' || strlen($hex) % 2 || !ctype_xdigit($hex)) {
            return '';
        }
        $lock = 'BambuFrame_' . $this->InstanceID;
        if (!IPS_SemaphoreEnter($lock, 2000)) {
            return '';
        }
        try {
            $bytes = $this->GetBuffer('Partial') . hex2bin($hex);
            while (strlen($bytes) >= 16) {
                $size = unpack('Vsize', $bytes)['size'];
                if ($size < 4 || $size > 1048576) {
                    $this->SetBuffer('Partial', '');
                    $this->SetBuffer('Login', '');
                    BAMBU_RestartCamera($owner, $this->InstanceID);
                    return '';
                }
                if (strlen($bytes) < 16 + $size) {
                    break;
                }
                $jpeg = substr($bytes, 16, $size);
                $bytes = substr($bytes, 16 + $size);
                if (str_starts_with($jpeg, "\xFF\xD8") && str_ends_with($jpeg, "\xFF\xD9")) {
                    $this->SetBuffer('LastImage', (string)time());
                    BAMBU_CameraData($owner, $this->InstanceID, base64_encode($jpeg), '');
                }
            }
            $this->SetBuffer('Partial', $bytes);
        } finally {
            IPS_SemaphoreLeave($lock);
        }
        return '';
    }
}
