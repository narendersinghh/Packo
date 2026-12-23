plugins {
    id("com.android.application")
}

android {
    namespace = "app.packo.calls"
    compileSdk = 36

    defaultConfig {
        // Choose the final name before the app is registered with Google: it cannot be changed afterwards.
        applicationId = "app.packo.calls"
        minSdk = 26
        targetSdk = 36
        versionCode = 1
        versionName = "1.0"
    }
    compileOptions {
        sourceCompatibility = JavaVersion.VERSION_17
        targetCompatibility = JavaVersion.VERSION_17
    }
}

dependencies {
    // The only library in the app: sends calls later when there is no connection.
    implementation("androidx.work:work-runtime:2.12.0")
    testImplementation("junit:junit:4.13.2")
}
