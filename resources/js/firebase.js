// Import the functions you need from the SDKs you need
import { initializeApp } from "firebase/app";
import { getAnalytics } from "firebase/analytics";
// TODO: Add SDKs for Firebase products that you want to use
// https://firebase.google.com/docs/web/setup#available-libraries

// Your web app's Firebase configuration
// For Firebase JS SDK v7.20.0 and later, measurementId is optional
const firebaseConfig = {
  apiKey: "AIzaSyCurBTiM8jw_g9XjVSzbKDgZ-jnSto9JCE",
  authDomain: "yeha-app-80af8.firebaseapp.com",
  projectId: "yeha-app-80af8",
  storageBucket: "yeha-app-80af8.firebasestorage.app",
  messagingSenderId: "549756703781",
  appId: "1:549756703781:web:c93ef57dd6320591021bcc",
  measurementId: "G-36HNN81F3Y"
};

// Initialize Firebase
const app = initializeApp(firebaseConfig);
const analytics = getAnalytics(app);

export { app, analytics };
