<?php

/**
 * SPDX-FileCopyrightText: 2026 Manuel Buchner and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

declare(strict_types=1);

namespace OCA\External_Trashbin\Tests;

use OCA\External_Trashbin\Listener\EventListener;
use PHPUnit\Framework\TestCase;

/**
 * Public-link deletes have no session user, so the trash owner comes from the node path.
 */
final class EventListenerTest extends TestCase {
    public function testPublicLinkDeleteBelongsToTheMountingUser(): void {
        self::assertSame('alice', EventListener::getPathOwner('/alice/files/Ext/linked/a.txt'));
    }

    public function testPathOutsideAUserFolderHasNoOwner(): void {
        self::assertNull(EventListener::getPathOwner('/alice/files_trashbin/a.txt'));
        self::assertNull(EventListener::getPathOwner('//files/a.txt'));
        self::assertNull(EventListener::getPathOwner('/alice'));
    }
}
