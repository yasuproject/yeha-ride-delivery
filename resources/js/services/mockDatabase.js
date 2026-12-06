const MEKELLE_LANDMARKS = [
  { lat: 13.4674, lng: 39.5335, address: "Alula Aba Nega Airport (MQX), Mekelle" },
  { lat: 13.4979, lng: 39.4614, address: "Hawelti Martyrs Monument, Mekelle" },
  { lat: 13.4967, lng: 39.4753, address: "Romanat Square, Kedamay Weyane" },
  { lat: 13.4793, lng: 39.4856, address: "Mekelle University, Endayesus Campus" },
  { lat: 13.4858, lng: 39.4602, address: "Adi Haki Campus, Mekelle" },
  { lat: 13.5112, lng: 39.4618, address: "Ayder Comprehensive Specialized Hospital" },
  { lat: 13.4578, lng: 39.5469, address: "Quiha Square, Mekelle" },
  { lat: 13.5236, lng: 39.4722, address: "Lachi North Gate, Mekelle" },
  { lat: 13.5081, lng: 39.4834, address: "Semen Sub-City, St. Gebriel" },
  { lat: 13.4892, lng: 39.4741, address: "Hadnet Sub-City, Planet Hotel" }
];
const mockCompanies = [
  {
    id: "comp_yeha",
    slug: "yeha-ride",
    status: "active",
    subscriptionPlan: "enterprise",
    subscriptionExpiresAt: "2027-12-31",
    createdAt: "2025-01-15T08:00:00Z",
    branding: {
      companyName: "Yeha Ride & Delivery",
      tagline: "Mekelle Executive Mobility",
      logoText: "YEHA",
      primaryColor: "#111111",
      secondaryColor: "#D4AF37",
      accentColor: "#C59B27",
      supportPhone: "+251 34 440 4400",
      supportEmail: "ops@yeharide.et",
      address: "Hawelti Sub-City, Mekelle, Tigray",
      website: "https://yeharide.et",
      currency: "ETB",
      timezone: "Africa/Addis_Ababa",
      defaultLanguage: "en",
      enabledLanguages: ["ti", "en", "am"],
      dateFormat: "YYYY-MM-DD",
      numberFormat: "1,234.56"
    },
    modules: {
      rideHailing: true,
      delivery: true,
      callCenter: true,
      corporateAccounts: true,
      walletPayouts: true
    },
    fareConfig: {
      baseFare: 130,
      perKm: 40,
      perMinute: 3,
      minimumFare: 150,
      commissionPercent: 15,
      deliveryBaseFare: 110,
      deliveryPerKm: 32,
      cancellationFee: 50,
      currency: "ETB"
    },
    stats: {
      totalDrivers: 348,
      onlineDrivers: 162,
      totalPassengers: 14820,
      totalRides: 52410,
      monthlyRevenue: 3940200
    }
  }
];
const ALL_MODULES = [
  "super_admin_dashboard",
  "companies",
  "company_dashboard",
  "dispatch",
  "call_center",
  "drivers",
  "passengers",
  "rides",
  "deliveries",
  "finance",
  "support",
  "notifications",
  "reports",
  "settings",
  "rbac",
  "audit_logs"
];
const ALL_ACTIONS = ["view", "create", "edit", "delete", "approve", "reject", "assign", "export", "manage_settings"];
function fullPerms() {
  return ALL_MODULES.reduce((acc, mod) => {
    acc[mod] = [...ALL_ACTIONS];
    return acc;
  }, {});
}
function emptyPerms() {
  return ALL_MODULES.reduce((acc, mod) => {
    acc[mod] = [];
    return acc;
  }, {});
}
const mockRoles = [
  {
    key: "super_admin",
    name: "Super Admin",
    description: "Platform-wide governance across all white-label tenant companies.",
    isSystem: true,
    defaultRoute: "/super-admin",
    permissions: fullPerms()
  },
  {
    key: "company_owner",
    name: "Company Owner",
    description: "Executive owner with full access inside their assigned tenant.",
    isSystem: true,
    defaultRoute: "/admin",
    permissions: {
      ...fullPerms(),
      super_admin_dashboard: [],
      companies: []
    }
  },
  {
    key: "company_admin",
    name: "Company Admin",
    description: "Full operational, fleet, finance, and white-label settings inside tenant.",
    isSystem: true,
    defaultRoute: "/admin",
    permissions: {
      ...fullPerms(),
      super_admin_dashboard: [],
      companies: []
    }
  },
  {
    key: "operations_manager",
    name: "Operations Manager",
    description: "Fleet operations, dispatch, ride oversight, and driver onboarding.",
    isSystem: true,
    defaultRoute: "/admin",
    permissions: {
      ...emptyPerms(),
      company_dashboard: ["view", "export"],
      dispatch: ["view", "create", "edit", "assign"],
      call_center: ["view", "create", "assign"],
      drivers: ["view", "create", "edit", "approve", "reject"],
      passengers: ["view", "edit"],
      rides: ["view", "edit", "assign", "export"],
      deliveries: ["view", "create", "edit", "assign"],
      support: ["view", "edit", "assign"],
      reports: ["view", "export"]
    }
  },
  {
    key: "dispatcher",
    name: "Dispatcher",
    description: "Real-time Mekelle dispatch map, ride creation, driver matching, and reassignment.",
    isSystem: true,
    defaultRoute: "/dispatcher",
    permissions: {
      ...emptyPerms(),
      dispatch: ["view", "create", "edit", "assign"],
      drivers: ["view"],
      passengers: ["view", "create"],
      rides: ["view", "create", "edit", "assign"],
      deliveries: ["view", "create", "assign"]
    }
  },
  {
    key: "call_center",
    name: "Call Center Agent",
    description: "Telephone passenger registration, manual booking, and driver assignment.",
    isSystem: true,
    defaultRoute: "/call-center",
    permissions: {
      ...emptyPerms(),
      call_center: ["view", "create", "assign"],
      passengers: ["view", "create", "edit"],
      rides: ["view", "create"],
      drivers: ["view"]
    }
  },
  {
    key: "finance_manager",
    name: "Finance Manager",
    description: "Revenue reconciliation, driver payouts, commission rules, and financial exports.",
    isSystem: true,
    defaultRoute: "/finance",
    permissions: {
      ...emptyPerms(),
      company_dashboard: ["view"],
      finance: ["view", "create", "edit", "approve", "reject", "export", "manage_settings"],
      rides: ["view", "export"],
      deliveries: ["view", "export"],
      drivers: ["view"],
      reports: ["view", "export"]
    }
  },
  {
    key: "accountant",
    name: "Accountant",
    description: "Ledgers, wallet deposits/refunds, and reconciliation reporting.",
    isSystem: true,
    defaultRoute: "/finance",
    permissions: {
      ...emptyPerms(),
      finance: ["view", "create", "export"],
      rides: ["view", "export"],
      reports: ["view", "export"]
    }
  },
  {
    key: "customer_support",
    name: "Customer Support",
    description: "Passenger/driver complaint tickets, notes, and resolution.",
    isSystem: true,
    defaultRoute: "/support",
    permissions: {
      ...emptyPerms(),
      support: ["view", "create", "edit", "assign"],
      passengers: ["view", "edit"],
      drivers: ["view"],
      rides: ["view"],
      notifications: ["view", "create"]
    }
  },
  {
    key: "driver_manager",
    name: "Driver Manager",
    description: "Driver verification, license/vehicle approvals, and fleet compliance.",
    isSystem: true,
    defaultRoute: "/drivers",
    permissions: {
      ...emptyPerms(),
      drivers: ["view", "create", "edit", "approve", "reject", "export"],
      rides: ["view"],
      reports: ["view"]
    }
  },
  {
    key: "auditor",
    name: "Read-only Auditor",
    description: "Read-only access to operations, finance ledgers, reports, and audit logs.",
    isSystem: true,
    defaultRoute: "/reports",
    permissions: {
      ...emptyPerms(),
      company_dashboard: ["view"],
      drivers: ["view"],
      passengers: ["view"],
      rides: ["view", "export"],
      deliveries: ["view", "export"],
      finance: ["view", "export"],
      reports: ["view", "export"],
      audit_logs: ["view", "export"]
    }
  }
];
const mockUsers = [
  {
    id: "usr_super",
    companyId: "comp_yeha",
    name: "Gebremedhin Abraha",
    email: "super@yeharide.et",
    phone: "+251914200001",
    role: "super_admin",
    status: "active",
    lastLoginAt: "2026-12-04T07:40:00Z"
  },
  {
    id: "usr_admin",
    companyId: "comp_yeha",
    name: "Freweyni Hailu",
    email: "admin@yeharide.et",
    phone: "+251914200002",
    role: "company_admin",
    status: "active",
    lastLoginAt: "2026-12-04T08:05:00Z"
  },
  {
    id: "usr_dispatch",
    companyId: "comp_yeha",
    name: "Kibrom Berhe",
    email: "dispatch@yeharide.et",
    phone: "+251914200003",
    role: "dispatcher",
    status: "active",
    lastLoginAt: "2026-12-04T08:10:00Z"
  },
  {
    id: "usr_callcenter",
    companyId: "comp_yeha",
    name: "Mebrat Tekle",
    email: "callcenter@yeharide.et",
    phone: "+251914200004",
    role: "call_center",
    status: "active",
    lastLoginAt: "2026-12-04T08:12:00Z"
  },
  {
    id: "usr_finance",
    companyId: "comp_yeha",
    name: "Amanuel Gidey",
    email: "finance@yeharide.et",
    phone: "+251914200005",
    role: "finance_manager",
    status: "active",
    lastLoginAt: "2026-12-04T07:55:00Z"
  },
  {
    id: "usr_support",
    companyId: "comp_yeha",
    name: "Tigisti Hadush",
    email: "support@yeharide.et",
    phone: "+251914200006",
    role: "customer_support",
    status: "active",
    lastLoginAt: "2026-12-04T08:00:00Z"
  },
  {
    id: "usr_auditor",
    companyId: "comp_yeha",
    name: "Kahsay Woldu",
    email: "auditor@yeharide.et",
    phone: "+251914200007",
    role: "auditor",
    status: "active",
    lastLoginAt: "2026-12-04T07:30:00Z"
  }
];
const mockDrivers = [
  {
    id: "drv_01",
    companyId: "comp_yeha",
    name: "Tesfay Gebru",
    phone: "+251 914 452 190",
    email: "tesfay.g@yehadriver.et",
    avatarUrl: "/images/drivers/driver_portrait_abebe_1796402449003.jpg",
    vehicleModel: "Toyota Corolla 2022",
    vehicleColor: "Matte Black",
    plateNumber: "TG-3-B48210",
    vehicleType: "sedan",
    availability: "online",
    verificationStatus: "approved",
    location: { lat: 13.4955, lng: 39.4731, address: "Romanat Square, Kedamay Weyane" },
    lastLocationAt: "2026-12-04T08:29:00Z",
    rating: 4.94,
    totalRides: 1420,
    earningsToday: 2840,
    walletBalance: 6420,
    complaintsCount: 0,
    joinedAt: "2025-03-11",
    documents: [
      { id: "doc_1", type: "driving_license", documentNumber: "TG-DL-882910", expiresAt: "2028-04-10", status: "verified" },
      { id: "doc_2", type: "vehicle_registration", documentNumber: "MK-REG-48210", expiresAt: "2027-09-01", status: "verified" }
    ]
  },
  {
    id: "drv_02",
    companyId: "comp_yeha",
    name: "Mahlet Tsegay",
    phone: "+251 914 883 410",
    email: "mahlet.t@yehadriver.et",
    avatarUrl: "/images/drivers/driver_portrait_tigist_1796402450073.jpg",
    vehicleModel: "Suzuki Dzire 2023",
    vehicleColor: "Pearl White",
    plateNumber: "TG-3-C19204",
    vehicleType: "sedan",
    availability: "online",
    verificationStatus: "approved",
    location: { lat: 13.4991, lng: 39.4638, address: "Hawelti Monument Junction" },
    lastLocationAt: "2026-12-04T08:30:00Z",
    rating: 4.97,
    totalRides: 980,
    earningsToday: 3190,
    walletBalance: 9150,
    complaintsCount: 0,
    joinedAt: "2025-06-22",
    documents: [
      { id: "doc_3", type: "driving_license", documentNumber: "TG-DL-912044", expiresAt: "2029-01-15", status: "verified" },
      { id: "doc_4", type: "insurance", documentNumber: "NIC-INS-22019", expiresAt: "2027-05-30", status: "verified" }
    ]
  },
  {
    id: "drv_03",
    companyId: "comp_yeha",
    name: "Dawit Kiros",
    phone: "+251 914 771 205",
    email: "dawit.k@yehadriver.et",
    avatarUrl: "/images/drivers/driver_portrait_dawit_1796402449064.jpg",
    vehicleModel: "Hyundai Tucson 2021",
    vehicleColor: "Graphite Gray",
    plateNumber: "TG-3-A90412",
    vehicleType: "suv",
    availability: "busy",
    verificationStatus: "approved",
    location: { lat: 13.4704, lng: 39.5241, address: "Alula Aba Nega Airport Rd" },
    lastLocationAt: "2026-12-04T08:28:00Z",
    rating: 4.86,
    totalRides: 2115,
    earningsToday: 4120,
    walletBalance: 11280,
    complaintsCount: 1,
    joinedAt: "2025-02-01",
    documents: [
      { id: "doc_5", type: "driving_license", documentNumber: "TG-DL-550192", expiresAt: "2028-11-20", status: "verified" }
    ]
  },
  {
    id: "drv_04",
    companyId: "comp_yeha",
    name: "Hagos Redae",
    phone: "+251 924 309 841",
    email: "hagos.r@yehadriver.et",
    vehicleModel: "Toyota Yaris 2020",
    vehicleColor: "Silver",
    plateNumber: "TG-3-B71290",
    vehicleType: "sedan",
    availability: "online",
    verificationStatus: "approved",
    location: { lat: 13.5089, lng: 39.4642, address: "Ayder Hospital Main Gate" },
    lastLocationAt: "2026-12-04T08:27:00Z",
    rating: 4.81,
    totalRides: 615,
    earningsToday: 1950,
    walletBalance: 3890,
    complaintsCount: 0,
    joinedAt: "2025-10-08",
    documents: [
      { id: "doc_6", type: "driving_license", documentNumber: "TG-DL-774123", expiresAt: "2027-08-19", status: "verified" }
    ]
  },
  {
    id: "drv_05",
    companyId: "comp_yeha",
    name: "Mulugeta Haftu",
    phone: "+251 914 667 320",
    email: "mulugeta.h@yehadriver.et",
    vehicleModel: "Bajaj Boxer Courier",
    vehicleColor: "Black / Gold",
    plateNumber: "TG-3-M33108",
    vehicleType: "motorbike",
    availability: "online",
    verificationStatus: "approved",
    location: { lat: 13.4892, lng: 39.4765, address: "Hadnet Sub-City, Mekelle" },
    lastLocationAt: "2026-12-04T08:31:00Z",
    rating: 4.91,
    totalRides: 890,
    earningsToday: 1640,
    walletBalance: 4120,
    complaintsCount: 0,
    joinedAt: "2026-01-19",
    documents: [
      { id: "doc_7", type: "driving_license", documentNumber: "TG-DL-663201", expiresAt: "2028-02-28", status: "verified" }
    ]
  },
  {
    id: "drv_06",
    companyId: "comp_yeha",
    name: "Yohannes Araya",
    phone: "+251 944 120 983",
    email: "yohannes.a@yehadriver.et",
    vehicleModel: "Toyota Vitz 2019",
    vehicleColor: "Slate Blue",
    plateNumber: "TG-3-C55821",
    vehicleType: "sedan",
    availability: "offline",
    verificationStatus: "pending",
    location: { lat: 13.4841, lng: 39.4629, address: "Adi Haki Square" },
    lastLocationAt: "2026-12-04T06:15:00Z",
    rating: 4.5,
    totalRides: 0,
    earningsToday: 0,
    walletBalance: 0,
    complaintsCount: 0,
    joinedAt: "2026-12-01",
    documents: [
      { id: "doc_8", type: "driving_license", documentNumber: "TG-DL-991024", expiresAt: "2029-06-12", status: "pending" }
    ]
  }
];
const mockPassengers = [
  {
    id: "pas_01",
    companyId: "comp_yeha",
    name: "Selamawit Kahsay",
    phone: "+251 914 234 567",
    email: "selamawit.k@gmail.com",
    status: "active",
    totalRides: 48,
    walletBalance: 1450,
    rating: 4.95,
    complaintsCount: 0,
    notes: "Prefers Alula Aba Nega Airport arrivals pickup lane.",
    createdAt: "2025-04-12"
  },
  {
    id: "pas_02",
    companyId: "comp_yeha",
    name: "Aregawi Berhe",
    phone: "+251 914 765 432",
    email: "aregawi.b@ethionet.et",
    status: "active",
    totalRides: 23,
    walletBalance: 320,
    rating: 4.8,
    complaintsCount: 1,
    notes: "Faculty commuter between Adi Haki and Endayesus campuses.",
    createdAt: "2025-07-09"
  },
  {
    id: "pas_03",
    companyId: "comp_yeha",
    name: "Rahel Gebremariam",
    phone: "+251 914 551 908",
    email: "rahel.g@outlook.com",
    status: "active",
    totalRides: 71,
    walletBalance: 2890,
    rating: 4.98,
    complaintsCount: 0,
    notes: "Daily morning trip Semen Sub-City to Kedamay Weyane.",
    createdAt: "2025-02-18"
  },
  {
    id: "pas_04",
    companyId: "comp_yeha",
    name: "Filmon Tekle",
    phone: "+251 934 118 442",
    status: "suspended",
    totalRides: 5,
    walletBalance: 0,
    rating: 3.4,
    complaintsCount: 2,
    notes: "Pending settlement for unpaid cash trip YH-2026-1091.",
    createdAt: "2026-06-21"
  }
];
const mockRides = [
  {
    id: "ride_01",
    reference: "YH-2026-8841",
    companyId: "comp_yeha",
    passengerId: "pas_01",
    passengerName: "Selamawit Kahsay",
    passengerPhone: "+251 914 234 567",
    driverId: "drv_03",
    driverName: "Dawit Kiros",
    driverPhone: "+251 914 771 205",
    driverPlate: "TG-3-A90412",
    pickup: MEKELLE_LANDMARKS[0],
    destination: MEKELLE_LANDMARKS[2],
    distanceKm: 8.9,
    durationMin: 21,
    fareAmount: 549,
    commissionAmount: 82.35,
    driverEarnings: 466.65,
    currency: "ETB",
    paymentMethod: "telebirr",
    paymentStatus: "paid",
    status: "in_progress",
    source: "dispatcher",
    createdAt: "2026-12-04T08:12:00Z",
    timeline: [
      { status: "pending", timestamp: "2026-12-04T08:12:00Z", actor: "Kibrom Berhe (Dispatcher)" },
      { status: "driver_assigned", timestamp: "2026-12-04T08:13:10Z", actor: "Kibrom Berhe (Dispatcher)" },
      { status: "accepted", timestamp: "2026-12-04T08:13:45Z", actor: "Dawit Kiros" },
      { status: "arrived", timestamp: "2026-12-04T08:19:00Z", actor: "Dawit Kiros" },
      { status: "in_progress", timestamp: "2026-12-04T08:21:15Z", actor: "Dawit Kiros" }
    ]
  },
  {
    id: "ride_02",
    reference: "YH-2026-8842",
    companyId: "comp_yeha",
    passengerId: "pas_02",
    passengerName: "Aregawi Berhe",
    passengerPhone: "+251 914 765 432",
    pickup: MEKELLE_LANDMARKS[4],
    destination: MEKELLE_LANDMARKS[3],
    distanceKm: 3.7,
    durationMin: 11,
    fareAmount: 311,
    commissionAmount: 46.65,
    driverEarnings: 264.35,
    currency: "ETB",
    paymentMethod: "cash",
    paymentStatus: "pending",
    status: "searching",
    source: "call_center",
    createdAt: "2026-12-04T08:26:00Z",
    timeline: [
      { status: "pending", timestamp: "2026-12-04T08:26:00Z", actor: "Mebrat Tekle (Call Center)" },
      { status: "searching", timestamp: "2026-12-04T08:26:05Z", actor: "System Dispatch" }
    ]
  },
  {
    id: "ride_03",
    reference: "YH-2026-8839",
    companyId: "comp_yeha",
    passengerId: "pas_03",
    passengerName: "Rahel Gebremariam",
    passengerPhone: "+251 914 551 908",
    driverId: "drv_01",
    driverName: "Tesfay Gebru",
    driverPhone: "+251 914 452 190",
    driverPlate: "TG-3-B48210",
    pickup: MEKELLE_LANDMARKS[8],
    destination: MEKELLE_LANDMARKS[2],
    distanceKm: 2.8,
    durationMin: 9,
    fareAmount: 269,
    commissionAmount: 40.35,
    driverEarnings: 228.65,
    currency: "ETB",
    paymentMethod: "cbe_birr",
    paymentStatus: "paid",
    status: "completed",
    source: "passenger_app",
    createdAt: "2026-12-04T07:20:00Z",
    timeline: [
      { status: "pending", timestamp: "2026-12-04T07:20:00Z", actor: "Passenger App" },
      { status: "driver_assigned", timestamp: "2026-12-04T07:20:22Z", actor: "Auto Dispatch" },
      { status: "accepted", timestamp: "2026-12-04T07:20:40Z", actor: "Tesfay Gebru" },
      { status: "in_progress", timestamp: "2026-12-04T07:28:00Z", actor: "Tesfay Gebru" },
      { status: "completed", timestamp: "2026-12-04T07:38:00Z", actor: "Tesfay Gebru" }
    ]
  },
  {
    id: "ride_04",
    reference: "YH-2026-8840",
    companyId: "comp_yeha",
    passengerId: "pas_01",
    passengerName: "Selamawit Kahsay",
    passengerPhone: "+251 914 234 567",
    driverId: "drv_02",
    driverName: "Mahlet Tsegay",
    driverPhone: "+251 914 883 410",
    driverPlate: "TG-3-C19204",
    pickup: MEKELLE_LANDMARKS[1],
    destination: MEKELLE_LANDMARKS[5],
    distanceKm: 2.1,
    durationMin: 8,
    fareAmount: 238,
    commissionAmount: 35.7,
    driverEarnings: 202.3,
    currency: "ETB",
    paymentMethod: "wallet",
    paymentStatus: "paid",
    status: "completed",
    source: "passenger_app",
    createdAt: "2026-12-04T06:45:00Z",
    timeline: [
      { status: "pending", timestamp: "2026-12-04T06:45:00Z", actor: "Passenger App" },
      { status: "accepted", timestamp: "2026-12-04T06:45:30Z", actor: "Mahlet Tsegay" },
      { status: "completed", timestamp: "2026-12-04T06:58:00Z", actor: "Mahlet Tsegay" }
    ]
  },
  {
    id: "ride_05",
    reference: "YH-2026-8843",
    companyId: "comp_yeha",
    passengerId: "pas_03",
    passengerName: "Rahel Gebremariam",
    passengerPhone: "+251 914 551 908",
    pickup: MEKELLE_LANDMARKS[0],
    destination: MEKELLE_LANDMARKS[9],
    distanceKm: 8.7,
    durationMin: 20,
    fareAmount: 538,
    commissionAmount: 80.7,
    driverEarnings: 457.3,
    currency: "ETB",
    paymentMethod: "telebirr",
    paymentStatus: "pending",
    status: "pending",
    source: "scheduled",
    scheduledFor: "2026-12-04T14:30:00Z",
    createdAt: "2026-12-04T08:05:00Z",
    timeline: [
      { status: "pending", timestamp: "2026-12-04T08:05:00Z", actor: "Passenger App (Scheduled)" }
    ]
  }
];
const mockDeliveries = [
  {
    id: "del_01",
    trackingCode: "YHD-9041",
    companyId: "comp_yeha",
    senderName: "Mekelle Central Pharmacy",
    senderPhone: "+251 34 440 1100",
    recipientName: "Ayder Hospital Lab Desk",
    recipientPhone: "+251 914 334 890",
    pickup: MEKELLE_LANDMARKS[2],
    dropoff: MEKELLE_LANDMARKS[5],
    packageDescription: "Medical Samples & Sealed Box",
    weightKg: 2.5,
    distanceKm: 2.7,
    feeAmount: 196,
    currency: "ETB",
    courierId: "drv_05",
    courierName: "Mulugeta Haftu",
    status: "in_transit",
    createdAt: "2026-12-04T08:02:00Z"
  },
  {
    id: "del_02",
    trackingCode: "YHD-9042",
    companyId: "comp_yeha",
    senderName: "Kedamay Weyane Roasters",
    senderPhone: "+251 34 441 2400",
    recipientName: "Planet Hotel Concierge",
    recipientPhone: "+251 34 441 0000",
    pickup: MEKELLE_LANDMARKS[2],
    dropoff: MEKELLE_LANDMARKS[9],
    packageDescription: "10kg Roasted Coffee Beans",
    weightKg: 10,
    distanceKm: 1.4,
    feeAmount: 155,
    currency: "ETB",
    status: "pending",
    createdAt: "2026-12-04T08:20:00Z"
  }
];
const mockTransactions = [
  {
    id: "txn_01",
    reference: "TXN-8841-R",
    companyId: "comp_yeha",
    type: "ride_fare",
    direction: "credit",
    amount: 269,
    currency: "ETB",
    paymentMethod: "cbe_birr",
    partyName: "Rahel Gebremariam",
    partyRole: "passenger",
    status: "completed",
    createdAt: "2026-12-04T07:38:00Z"
  },
  {
    id: "txn_02",
    reference: "TXN-8841-C",
    companyId: "comp_yeha",
    type: "commission",
    direction: "credit",
    amount: 40.35,
    currency: "ETB",
    paymentMethod: "wallet",
    partyName: "Yeha Ride & Delivery",
    partyRole: "company",
    status: "completed",
    createdAt: "2026-12-04T07:38:05Z"
  },
  {
    id: "txn_03",
    reference: "TXN-8840-R",
    companyId: "comp_yeha",
    type: "ride_fare",
    direction: "credit",
    amount: 238,
    currency: "ETB",
    paymentMethod: "wallet",
    partyName: "Selamawit Kahsay",
    partyRole: "passenger",
    status: "completed",
    createdAt: "2026-12-04T06:58:00Z"
  },
  {
    id: "txn_04",
    reference: "TXN-PAY-402",
    companyId: "comp_yeha",
    type: "driver_payout",
    direction: "debit",
    amount: 4500,
    currency: "ETB",
    paymentMethod: "telebirr",
    partyName: "Tesfay Gebru",
    partyRole: "driver",
    status: "completed",
    createdAt: "2026-12-03T17:30:00Z"
  },
  {
    id: "txn_05",
    reference: "TXN-DEP-118",
    companyId: "comp_yeha",
    type: "wallet_deposit",
    direction: "credit",
    amount: 2e3,
    currency: "ETB",
    paymentMethod: "telebirr",
    partyName: "Selamawit Kahsay",
    partyRole: "passenger",
    status: "completed",
    createdAt: "2026-12-03T14:10:00Z"
  }
];
const mockPayouts = [
  {
    id: "pay_01",
    companyId: "comp_yeha",
    driverId: "drv_02",
    driverName: "Mahlet Tsegay",
    amount: 5e3,
    currency: "ETB",
    method: "telebirr",
    accountRef: "+251 914 883 410",
    status: "pending",
    requestedAt: "2026-12-04T07:15:00Z"
  },
  {
    id: "pay_02",
    companyId: "comp_yeha",
    driverId: "drv_03",
    driverName: "Dawit Kiros",
    amount: 6500,
    currency: "ETB",
    method: "cbe_birr",
    accountRef: "1000294810294",
    status: "pending",
    requestedAt: "2026-12-04T07:45:00Z"
  }
];
const mockSupportTickets = [
  {
    id: "tkt_01",
    ticketNumber: "SUP-4092",
    companyId: "comp_yeha",
    subject: "Telebirr double debit inquiry on trip YH-2026-8812",
    category: "payment",
    reporterType: "passenger",
    reporterName: "Aregawi Berhe",
    reporterPhone: "+251 914 765 432",
    assignedTo: "Tigisti Hadush",
    priority: "high",
    status: "open",
    rideReference: "YH-2026-8812",
    createdAt: "2026-12-04T07:35:00Z",
    notes: [
      {
        id: "tn_1",
        authorName: "Tigisti Hadush",
        authorRole: "Customer Support",
        content: "Checking Telebirr gateway reference with Finance team in Mekelle.",
        isInternal: true,
        createdAt: "2026-12-04T07:50:00Z"
      }
    ]
  },
  {
    id: "tkt_02",
    ticketNumber: "SUP-4091",
    companyId: "comp_yeha",
    subject: "Alula Aba Nega Airport parking fee reimbursement request",
    category: "driver_conduct",
    reporterType: "driver",
    reporterName: "Dawit Kiros",
    reporterPhone: "+251 914 771 205",
    assignedTo: "Tigisti Hadush",
    priority: "medium",
    status: "in_progress",
    rideReference: "YH-2026-8841",
    createdAt: "2026-12-04T06:50:00Z",
    notes: []
  }
];
const mockNotifications = [
  {
    id: "not_01",
    companyId: "comp_yeha",
    title: "Alula Aba Nega Airport Staging Rules",
    message: "All drivers waiting at Alula Aba Nega Airport (MQX) must stage in Zone B and keep Ably status active.",
    audience: "all_drivers",
    channel: "push",
    recipientCount: 348,
    status: "sent",
    sentAt: "2026-12-04T06:00:00Z"
  },
  {
    id: "not_02",
    companyId: "comp_yeha",
    title: "Mekelle Weekend 10% Wallet Bonus",
    message: "Top up via Telebirr this weekend and receive instant credit for Mekelle city & airport rides.",
    audience: "all_passengers",
    channel: "sms",
    recipientCount: 14820,
    status: "sent",
    sentAt: "2026-12-03T12:00:00Z"
  }
];
const mockNotificationTemplates = [
  {
    id: "tpl_1",
    name: "Driver Verification Approved",
    channel: "push",
    subject: "Your Yeha Driver Account is Active",
    body: "Congratulations! Your Tigray driving license and vehicle documents have been verified. You can now go online."
  },
  {
    id: "tpl_2",
    name: "Booking Confirmation SMS",
    channel: "sms",
    subject: "Yeha Ride Confirmed",
    body: "Driver {driver_name} ({plate}) is on the way to {pickup}. Est. fare: {fare} ETB."
  },
  {
    id: "tpl_3",
    name: "Payout Processed Email",
    channel: "email",
    subject: "Payout Settlement Receipt",
    body: "Your payout request of {amount} ETB via {method} has been settled."
  }
];
const mockAuditLogs = [
  {
    id: "aud_01",
    companyId: "comp_yeha",
    actorName: "Gebremedhin Abraha",
    actorRole: "super_admin",
    action: "driver.verified",
    resource: "Tesfay Gebru (TG-3-B48210)",
    details: "Approved Tigray driving license and vehicle registration for Mekelle fleet.",
    ipAddress: "196.188.42.19",
    createdAt: "2026-12-03T16:40:00Z"
  },
  {
    id: "aud_02",
    companyId: "comp_yeha",
    actorName: "Freweyni Hailu",
    actorRole: "company_admin",
    action: "settings.fare_updated",
    resource: "Fare Configuration",
    details: "Confirmed Mekelle base fare 130 ETB, 40 ETB/km, 3 ETB/min, 15% commission.",
    ipAddress: "196.188.14.88",
    createdAt: "2026-12-04T07:10:00Z"
  },
  {
    id: "aud_03",
    companyId: "comp_yeha",
    actorName: "Kibrom Berhe",
    actorRole: "dispatcher",
    action: "ride.driver_assigned",
    resource: "YH-2026-8841",
    details: "Manually assigned Dawit Kiros (TG-3-A90412) to Alula Aba Nega Airport pickup.",
    ipAddress: "196.188.14.91",
    createdAt: "2026-12-04T08:13:10Z"
  }
];
export {
  MEKELLE_LANDMARKS,
  mockAuditLogs,
  mockCompanies,
  mockDeliveries,
  mockDrivers,
  mockNotificationTemplates,
  mockNotifications,
  mockPassengers,
  mockPayouts,
  mockRides,
  mockRoles,
  mockSupportTickets,
  mockTransactions,
  mockUsers
};

