export type RoleKey =
  | 'super_admin'
  | 'company_owner'
  | 'company_admin'
  | 'operations_manager'
  | 'dispatcher'
  | 'call_center'
  | 'finance_manager'
  | 'accountant'
  | 'customer_support'
  | 'driver_manager'
  | 'auditor';

export type PermissionAction =
  | 'view'
  | 'create'
  | 'edit'
  | 'delete'
  | 'approve'
  | 'reject'
  | 'assign'
  | 'export'
  | 'manage_settings';

export type ResourceModule =
  | 'super_admin_dashboard'
  | 'companies'
  | 'company_dashboard'
  | 'dispatch'
  | 'call_center'
  | 'drivers'
  | 'passengers'
  | 'rides'
  | 'deliveries'
  | 'finance'
  | 'support'
  | 'notifications'
  | 'reports'
  | 'settings'
  | 'rbac'
  | 'audit_logs';

export type LanguageCode = 'en' | 'am' | 'ti';

export interface RoleDefinition {
  key: RoleKey;
  name: string;
  description: string;
  isSystem: boolean;
  defaultRoute: string;
  permissions: Record<ResourceModule, PermissionAction[]>;
}

export interface FareConfig {
  baseFare: number;
  perKm: number;
  perMinute: number;
  minimumFare: number;
  commissionPercent: number;
  deliveryBaseFare: number;
  deliveryPerKm: number;
  cancellationFee: number;
  currency: string;
}

export interface WhiteLabelConfig {
  companyName: string;
  tagline: string;
  logoText: string;
  logoUrl?: string;
  faviconUrl?: string;
  primaryColor: string;
  secondaryColor: string;
  accentColor: string;
  loginBackgroundUrl?: string;
  supportPhone: string;
  supportEmail: string;
  address: string;
  website: string;
  currency: string;
  timezone: string;
  defaultLanguage: LanguageCode;
  enabledLanguages: LanguageCode[];
  dateFormat: string;
  numberFormat: string;
}

export interface CompanyModules {
  rideHailing: boolean;
  delivery: boolean;
  callCenter: boolean;
  corporateAccounts: boolean;
  walletPayouts: boolean;
}

export interface CompanyTenant {
  id: string;
  slug: string;
  status: 'active' | 'suspended' | 'pending';
  subscriptionPlan: 'starter' | 'growth' | 'enterprise';
  subscriptionExpiresAt: string;
  createdAt: string;
  branding: WhiteLabelConfig;
  modules: CompanyModules;
  fareConfig: FareConfig;
  stats: {
    totalDrivers: number;
    onlineDrivers: number;
    totalPassengers: number;
    totalRides: number;
    monthlyRevenue: number;
  };
}

export interface AuthUser {
  id: string;
  companyId: string;
  name: string;
  email: string;
  phone: string;
  role: RoleKey;
  avatarUrl?: string;
  status: 'active' | 'locked' | 'inactive';
  lastLoginAt: string;
}

export interface LoginPayload {
  identifier: string; // email or phone
  password: string;
  rememberMe: boolean;
  companySlug?: string;
}

export interface GeoPoint {
  lat: number;
  lng: number;
  address: string;
}

export type DriverAvailability = 'online' | 'busy' | 'offline';
export type VerificationStatus = 'approved' | 'pending' | 'rejected' | 'suspended';

export interface DriverDocument {
  id: string;
  type: 'driving_license' | 'vehicle_registration' | 'insurance' | 'national_id';
  documentNumber: string;
  expiresAt: string;
  status: 'verified' | 'pending' | 'expired';
}

export interface Driver {
  id: string;
  companyId: string;
  name: string;
  phone: string;
  email: string;
  avatarUrl?: string;
  vehicleModel: string;
  vehicleColor: string;
  plateNumber: string;
  vehicleType: 'sedan' | 'suv' | 'minivan' | 'motorbike';
  availability: DriverAvailability;
  verificationStatus: VerificationStatus;
  location: GeoPoint;
  lastLocationAt: string;
  rating: number;
  totalRides: number;
  earningsToday: number;
  walletBalance: number;
  complaintsCount: number;
  documents: DriverDocument[];
  joinedAt: string;
}

export interface Passenger {
  id: string;
  companyId: string;
  name: string;
  phone: string;
  email?: string;
  status: 'active' | 'suspended';
  totalRides: number;
  walletBalance: number;
  rating: number;
  complaintsCount: number;
  notes: string;
  createdAt: string;
}

export type RideStatus =
  | 'pending'
  | 'searching'
  | 'driver_assigned'
  | 'accepted'
  | 'driver_arriving'
  | 'arrived'
  | 'in_progress'
  | 'completed'
  | 'cancelled';

export interface RideTimelineEvent {
  status: RideStatus;
  timestamp: string;
  actor: string;
  note?: string;
}

export interface Ride {
  id: string;
  reference: string;
  companyId: string;
  passengerId: string;
  passengerName: string;
  passengerPhone: string;
  driverId?: string;
  driverName?: string;
  driverPhone?: string;
  driverPlate?: string;
  pickup: GeoPoint;
  destination: GeoPoint;
  distanceKm: number;
  durationMin: number;
  fareAmount: number;
  commissionAmount: number;
  driverEarnings: number;
  currency: string;
  paymentMethod: 'cash' | 'telebirr' | 'cbe_birr' | 'wallet' | 'card';
  paymentStatus: 'paid' | 'pending' | 'refunded';
  status: RideStatus;
  source: 'passenger_app' | 'dispatcher' | 'call_center' | 'scheduled';
  scheduledFor?: string;
  createdAt: string;
  timeline: RideTimelineEvent[];
}

export type DeliveryStatus =
  | 'pending'
  | 'assigned'
  | 'picked_up'
  | 'in_transit'
  | 'delivered'
  | 'cancelled';

export interface Delivery {
  id: string;
  trackingCode: string;
  companyId: string;
  senderName: string;
  senderPhone: string;
  recipientName: string;
  recipientPhone: string;
  pickup: GeoPoint;
  dropoff: GeoPoint;
  packageDescription: string;
  weightKg: number;
  distanceKm: number;
  feeAmount: number;
  currency: string;
  courierId?: string;
  courierName?: string;
  status: DeliveryStatus;
  createdAt: string;
}

export interface Transaction {
  id: string;
  reference: string;
  companyId: string;
  type: 'ride_fare' | 'delivery_fee' | 'commission' | 'driver_payout' | 'wallet_deposit' | 'refund' | 'withdrawal';
  direction: 'credit' | 'debit';
  amount: number;
  currency: string;
  paymentMethod: 'cash' | 'telebirr' | 'cbe_birr' | 'wallet' | 'bank_transfer';
  partyName: string;
  partyRole: 'driver' | 'passenger' | 'company';
  status: 'completed' | 'pending' | 'failed';
  createdAt: string;
}

export interface PayoutRequest {
  id: string;
  companyId: string;
  driverId: string;
  driverName: string;
  amount: number;
  currency: string;
  method: 'telebirr' | 'cbe_birr' | 'bank_transfer';
  accountRef: string;
  status: 'pending' | 'approved' | 'rejected';
  requestedAt: string;
}

export interface TicketNote {
  id: string;
  authorName: string;
  authorRole: string;
  content: string;
  isInternal: boolean;
  createdAt: string;
}

export interface SupportTicket {
  id: string;
  ticketNumber: string;
  companyId: string;
  subject: string;
  category: 'ride_dispute' | 'driver_conduct' | 'payment' | 'delivery_issue' | 'app_bug';
  reporterType: 'passenger' | 'driver';
  reporterName: string;
  reporterPhone: string;
  assignedTo?: string;
  priority: 'low' | 'medium' | 'high' | 'urgent';
  status: 'open' | 'in_progress' | 'resolved' | 'closed';
  rideReference?: string;
  createdAt: string;
  notes: TicketNote[];
}

export interface NotificationCampaign {
  id: string;
  companyId: string;
  title: string;
  message: string;
  audience: 'all_drivers' | 'all_passengers' | 'individual' | 'group';
  channel: 'push' | 'sms' | 'email' | 'ably';
  recipientCount: number;
  status: 'sent' | 'scheduled' | 'draft';
  sentAt: string;
}

export interface NotificationTemplate {
  id: string;
  name: string;
  channel: 'push' | 'sms' | 'email';
  subject: string;
  body: string;
}

export interface AuditLog {
  id: string;
  companyId: string;
  actorName: string;
  actorRole: RoleKey;
  action: string;
  resource: string;
  details: string;
  ipAddress: string;
  createdAt: string;
}

export interface ApiPaginatedResponse<T> {
  data: T[];
  meta: {
    total: number;
    page: number;
    perPage: number;
    lastPage: number;
  };
}

export interface ApiErrorPayload {
  message: string;
  errors?: Record<string, string[]>;
  status: number;
}
