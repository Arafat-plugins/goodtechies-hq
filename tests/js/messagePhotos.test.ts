import assert from 'node:assert/strict';
import { test } from 'node:test';
import { messageFileRejection, namedPhoto } from '../../resources/js/Components/Messages/messages.ts';

test('a gallery photo with no extension is named by its type', () => {
    const photo = namedPhoto(new File(['x'], 'image:1234', { type: 'image/jpeg' }));

    assert.equal(photo.name, 'image-1234.jpg');
    assert.equal(messageFileRejection(photo), null);
});

test('a file that already has a name we take, or a type we do not, is left alone', () => {
    const named = new File(['x'], 'IMG_1.JPG', { type: 'image/jpeg' });
    const heic = new File(['x'], 'IMG_2.heic', { type: 'image/heic' });

    assert.equal(namedPhoto(named), named);
    assert.equal(namedPhoto(heic), heic);
});
