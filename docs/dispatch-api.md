# Telephone dispatch API

All dispatcher endpoints require a Sanctum bearer token and the `dispatch` module permission for the listed action. Driver endpoints require the per-driver bearer token.

## Dispatcher endpoints

| Method | Route | Permission | Purpose |
| --- | --- | --- | --- |
| `GET` | `/api/v1/dispatch/passengers/lookup?phone=0912345678` | `view` | Lookup a normalized passenger |
| `POST` | `/api/v1/dispatch/passengers` | `create` | Register a passenger |
| `GET` | `/api/v1/dispatch/drivers/nearby` | `view` | Find eligible nearby drivers |
| `POST` | `/api/v1/dispatch/bookings` | `create` | Create a telephone booking |
| `PATCH` | `/api/v1/dispatch/bookings/{ride}` | `edit` | Edit a pending/searching booking |
| `GET` | `/api/v1/dispatch/bookings/{ride}` | `view` | Read booking details |
| `POST` | `/api/v1/dispatch/bookings/{ride}/cancel` | `edit` | Cancel and free the driver |
| `POST` | `/api/v1/dispatch/bookings/{ride}/retry` | `assign` | Restart matching |
| `POST` | `/api/v1/dispatch/{ride}/assign` | `assign` | Manually assign an eligible driver |
| `POST` | `/api/v1/dispatch/offers/expire` | `manage` | Process expired offers |

### Register passenger

```json
{
  "firstName": "Abel",
  "lastName": "Tesfay",
  "phone": "0912345678"
}
```

Response:

```json
{
  "data": {
    "id": "pas_...",
    "name": "Abel Tesfay",
    "phone": "+251912345678",
    "status": "active"
  },
  "created": true,
  "duplicate": false
}
```

### Create telephone booking

```json
{
  "clientRequestId": "call-2026-001",
  "passengerName": "Abel Tesfay",
  "passengerPhone": "0912345678",
  "pickup": {
    "placeId": "place_...",
    "name": "Mekelle",
    "lat": 13.4967,
    "lng": 39.4753
  },
  "destination": {
    "name": "Ayder Referral Hospital",
    "lat": 13.4932,
    "lng": 39.4692
  },
  "paymentMethod": "cash",
  "source": "dispatcher",
  "notes": "Call passenger at the gate"
}
```

The API resolves place IDs, normalizes the phone, calculates fare, creates the ride, and starts matching. `clientRequestId` makes retries idempotent.

## Driver endpoints

| Method | Route | Purpose |
| --- | --- | --- |
| `GET` | `/api/v1/driver/dispatch/offers` | List pending offers |
| `POST` | `/api/v1/driver/dispatch/offers/{ride}/accept` | Accept one offer |
| `POST` | `/api/v1/driver/dispatch/offers/{ride}/reject` | Reject and retry |
| `POST` | `/api/v1/driver/trips/{ride}/arriving` | Mark arriving |
| `POST` | `/api/v1/driver/trips/{ride}/arrived` | Mark arrived |
| `POST` | `/api/v1/driver/trips/{ride}/start` | Start trip |
| `POST` | `/api/v1/driver/trips/{ride}/complete` | Complete trip |
| `POST` | `/api/v1/driver/trips/{ride}/cancel` | Cancel trip |

## Realtime channels and events

The configured prefix defaults to `yeha`:

- `yeha:dispatch`: `trip.requested`, `trip.accepted`, `trip.rejected`, `trip.expired`, `trip.assigned`, `trip.cancelled`, `trip.arriving`, `trip.arrived`, `trip.started`, `trip.completed`, `dispatch.no_driver`
- `yeha:drivers`: `driver.online`, `driver.offline`, `driver.location`, `availability.changed`, `trip.assigned`, `trip.completed`
- `yeha:driver:{driverId}`: driver-specific `trip.requested`, `trip.assigned`, `trip.cancelled`, and availability events

`trip.requested` includes `offerId`, `rideId`, `reference`, `attempt`, `expiresAt`, `distanceToPickupKm`, pickup/destination, passenger name/phone, fare, currency, and payment method.
