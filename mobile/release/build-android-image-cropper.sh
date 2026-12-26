#!/bin/bash
# expo-image-picker@10 needs com.theartofdev.edmodo:android-image-cropper:2.8.0, which only ever lived on the
# (now dead) jcenter. This rebuilds it from the upstream source tag 2.8.0 and installs it into ~/.m2 (mavenLocal),
# which mobile/android/build.gradle already searches. Run once per machine. Needs JAVA_HOME=JDK 8, ANDROID_HOME.
set -euo pipefail
: "${JAVA_HOME:?set JAVA_HOME to a JDK 8}"; : "${ANDROID_HOME:?set ANDROID_HOME}"
HERE="$(cd "$(dirname "$0")/.." && pwd)"            # mobile/
W="$(mktemp -d)"; trap 'rm -rf "$W"' EXIT
git clone --depth 1 --branch 2.8.0 https://github.com/ArthurHub/Android-Image-Cropper.git "$W/src"
mkdir -p "$W/b/cropper" && cp -R "$W/src/cropper/src" "$W/b/cropper/src"
cp -R "$HERE/android/gradle" "$HERE/android/gradlew" "$W/b/"
cd "$W/b"
echo "include ':cropper'" > settings.gradle
cat > build.gradle <<'G'
buildscript { repositories { google(); mavenCentral() }; dependencies { classpath 'com.android.tools.build:gradle:4.1.0' } }
allprojects { repositories { google(); mavenCentral() } }
G
cat > cropper/build.gradle <<'G'
apply plugin: 'com.android.library'
apply plugin: 'maven-publish'
android {
    compileSdkVersion 30
    defaultConfig { minSdkVersion 14; targetSdkVersion 30 }
    compileOptions { sourceCompatibility JavaVersion.VERSION_1_8; targetCompatibility JavaVersion.VERSION_1_8 }
}
dependencies {
    api "androidx.appcompat:appcompat:1.0.0"
    api "androidx.exifinterface:exifinterface:1.0.0"   // must be api: expo-image-picker uses ExifInterface directly
}
afterEvaluate {
    publishing { publications { release(MavenPublication) {
        from components.release
        groupId 'com.theartofdev.edmodo'; artifactId 'android-image-cropper'; version '2.8.0'
    } } }
}
G
echo "sdk.dir=$ANDROID_HOME" > local.properties
echo "android.useAndroidX=true" > gradle.properties
./gradlew :cropper:publishReleasePublicationToMavenLocal
echo "installed to ~/.m2/repository/com/theartofdev/edmodo/android-image-cropper/2.8.0"
