<?php

declare(strict_types=1);

namespace App\Models;

enum FamilyLevel: string
{
    case None = 'none';
    case Home = 'home_support';
    case Attend = 'participation';
    case Organize = 'co_organization';

    public function onsite(): bool
    {
        return in_array($this, [self::Attend, self::Organize], true);
    }

    public function label(): string
    {
        return match ($this) {
            self::None => 'без участия семьи',
            self::Home => 'помощь дома',
            self::Attend => 'участие в мероприятии',
            self::Organize => 'совместная организация',
        };
    }

    public function guidance(): string
    {
        return match ($this) {
            self::None => 'Все задания выполняют дети и педагоги в школе. Не привлекай родственников даже к подготовке.',
            self::Home => 'Дай одно добровольное задание с близкими дома до встречи и равноценный вариант в школе. На мероприятии нет родственников, не назначай им очные роли.',
            self::Attend => 'Включи близких в конкретное задание вместе с детьми на мероприятии. Организацию и подготовку берёт на себя педагог.',
            self::Organize => 'Включи близких как соорганизаторов. Укажи их задачу до встречи в плане подготовки и роль ведущего части мероприятия в сценарии.',
        };
    }
}
