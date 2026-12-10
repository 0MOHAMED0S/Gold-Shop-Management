<?php

namespace App\Enums;

enum RoleName: string
{
    case SUPER_ADMIN = 'super_admin';
    case OWNER = 'owner';
    case MANAGER = 'manager';
    case CASHIER = 'cashier';
    case ACCOUNTANT = 'accountant';
    case WORKSHOP_MANAGER = 'workshop_manager';
    case WAREHOUSE_KEEPER = 'warehouse_keeper';

    public function label(): string
    {
        return match ($this) {
            self::SUPER_ADMIN => 'Super Admin',
            self::OWNER => 'Owner',
            self::MANAGER => 'Manager',
            self::CASHIER => 'Cashier',
            self::ACCOUNTANT => 'Accountant',
            self::WORKSHOP_MANAGER => 'Workshop Manager',
            self::WAREHOUSE_KEEPER => 'Warehouse Keeper',
        };
    }

    /**
     * @return list<self>
     */
    public static function tenantRoles(): array
    {
        return [
            self::OWNER,
            self::MANAGER,
            self::CASHIER,
            self::ACCOUNTANT,
            self::WORKSHOP_MANAGER,
            self::WAREHOUSE_KEEPER,
        ];
    }
}
