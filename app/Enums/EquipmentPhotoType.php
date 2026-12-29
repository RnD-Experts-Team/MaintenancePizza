<?php

namespace App\Enums;

/** What a photo of an equipment unit shows. */
enum EquipmentPhotoType: string
{
    case FullView = 'full_view';
    case SerialTag = 'serial_tag';
    case Connections = 'connections';
    case Additional = 'additional';
}
