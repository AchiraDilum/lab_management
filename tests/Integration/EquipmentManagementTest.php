<?php

use PHPUnit\Framework\Attributes\TestDox;

// Chapter 5, second CRUD operation: the equipment catalog (process_equipment.php), from the admin's
// Equipment page. Create, the asset-tag uniqueness check, and an update that changes the status.
final class EquipmentManagementTest extends IntegrationTestCase
{
    #[TestDox('IT-28 Admin adds equipment, with the asset tag typed in lower case')]
    public function testCreateEquipment(): void
    {
        $admin = $this->signIn('admin', 'Admin');
        $page  = $admin->follow($admin->post('process_equipment.php', [
            'action' => 'create', 'name' => 'Benchtop pH Meter', 'asset_tag' => ' lab-0100 ',
            'category' => 'Analytical', 'location' => 'Lab B - Room 204',
        ]));

        $this->check('name "Benchtop pH Meter", tag " lab-0100 ", category "Analytical", location "Lab B - Room 204"',
            ['message' => 'Added Benchtop pH Meter (LAB-0100).', 'saved tag' => 'LAB-0100', 'status' => 'Available'],
            [
                'message'   => $page->flash(),
                'saved tag' => self::value("SELECT asset_tag FROM equipment WHERE name = 'Benchtop pH Meter'"),
                'status'    => self::value("SELECT status FROM equipment WHERE name = 'Benchtop pH Meter'"),
            ]);
    }

    #[TestDox('IT-29 Admin adds equipment with an asset tag that is taken')]
    public function testDuplicateAssetTag(): void
    {
        $admin = $this->signIn('admin', 'Admin');
        $page  = $admin->follow($admin->post('process_equipment.php', [
            'action' => 'create', 'name' => 'Second Microscope', 'asset_tag' => 'lab-0001',
            'category' => 'Microscopy', 'location' => 'Lab A - Room 101',
        ]));

        $this->check('name "Second Microscope", tag "lab-0001" (LAB-0001 is the Confocal Microscope)',
            ['error' => 'That tag is already used by Confocal Microscope.', 'equipment items' => 5],
            ['error' => $page->formErrors()['asset_tag'] ?? null, 'equipment items' => (int)self::value('SELECT COUNT(*) FROM equipment')]);
    }

    #[TestDox('IT-30 Admin sets equipment with an upcoming booking to Maintenance')]
    public function testMaintenanceWithUpcomingBooking(): void
    {
        $booking = self::addReservation(self::STUDENT, self::MICROSCOPE, self::tomorrow('10:00'), self::tomorrow('11:00'), 'Approved');
        $admin   = $this->signIn('admin', 'Admin');
        $page    = $admin->follow($admin->post('process_equipment.php', [
            'action' => 'update', 'equipment_id' => self::MICROSCOPE, 'name' => 'Confocal Microscope', 'asset_tag' => 'LAB-0001',
            'category' => 'Microscopy', 'location' => 'Lab A - Room 101', 'status' => 'Maintenance',
        ]));

        $this->check('Confocal Microscope: status Available → Maintenance; student1 has it approved tomorrow',
            [
                'message'         => "Saved changes to Confocal Microscope. It's now Maintenance. 1 upcoming booking was not cancelled."
                                   . " If it's pending, you can reject it in the approval queue."
                                   . " If it's approved, only its requester can cancel it, before it starts.",
                'equipment'       => 'Maintenance',
                'booking status'  => 'Approved',
            ],
            [
                'message'         => $page->flash(),
                'equipment'       => self::value('SELECT status FROM equipment WHERE equipment_id = ?', [self::MICROSCOPE]),
                'booking status'  => self::value('SELECT status FROM reservations WHERE reservation_id = ?', [$booking]),
            ]);
    }
}
