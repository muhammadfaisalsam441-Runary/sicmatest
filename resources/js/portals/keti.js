import { bookingModal } from '../alpine/booking-modal.js';
import { checkinPhotoInput } from '../alpine/checkin-photo.js';

export function registerKetiPortal(Alpine) {
    Alpine.data('bookingModal', bookingModal);
    Alpine.data('checkinPhotoInput', checkinPhotoInput);
}
