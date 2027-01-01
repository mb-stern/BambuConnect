<?php

declare(strict_types=1);

// Keep the previous module ID loadable for existing installations. No camera I/O.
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
        $this->Watch();
    }

    public function Watch(): void
    {
        $this->SetTimerInterval('StreamWatch', 0);
    }

    public function ReceiveData(string $JSONString): string
    {
        return '';
    }
}
