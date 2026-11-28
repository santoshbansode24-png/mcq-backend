import React, { useState, useEffect, useRef } from 'react';
import {
    View, Text, StyleSheet, TouchableOpacity, ActivityIndicator, Alert,
    Animated, Dimensions, StatusBar, Platform, SafeAreaView, Pressable, BackHandler
} from 'react-native';
import { Ionicons } from '@expo/vector-icons';
import { LinearGradient } from 'expo-linear-gradient';
import { Audio } from 'expo-av'; // Import Audio
import { useTheme } from '../context/ThemeContext';
import { useLanguage } from '../context/LanguageContext';
import { fetchFlashcards, markSetCompleted } from '../api/content'; // Import from content.js for caching

import { fonts } from '../styles/typography';
import AsyncStorage from '@react-native-async-storage/async-storage'; // Import AsyncStorage
import axios from 'axios';
import { API_URL } from '../api/config';

const { width } = Dimensions.get('window');
const STATUSBAR_HEIGHT = Platform.OS === 'android' ? StatusBar.currentHeight : 0;
const SWIPE_THRESHOLD = 100; // Reduced for easier swiping

// --- ISOLATED TIMER COMPONENT ---
const StudyTimer = React.memo(({ initialSeconds, isActive, onFinish }) => {
    const [seconds, setSeconds] = useState(initialSeconds);
    
    useEffect(() => {
        setSeconds(initialSeconds);
    }, [initialSeconds]);

    useEffect(() => {
        let interval = null;
        if (isActive && seconds > 0) {
            interval = setInterval(() => {
                setSeconds(prev => prev - 1);
            }, 1000);
        } else if (seconds === 0 && isActive) {
            onFinish();
        }
        return () => clearInterval(interval);
    }, [isActive, seconds, onFinish]);

    const format = (s) => {
        const m = Math.floor(s / 60);
        const sec = s % 60;
        return `${m}:${sec < 10 ? '0' : ''}${sec}`;
    };

    if (!isActive) return null;

    return (
        <View style={styles.timerContainer}>
            <Text style={styles.timerText}>{format(seconds)}</Text>
            <TouchableOpacity onPress={onFinish}>
                <Ionicons name="checkmark-circle" size={24} color="#4f46e5" />
            </TouchableOpacity>
        </View>
    );
});

// Colorful gradient combinations for cards
const CARD_GRADIENTS = [
    ['#8E2DE2', '#4A00E0'], // Rich Violet
    ['#1f4037', '#99f2c8'], // Emerald Dark (Green is readable)
    ['#C33764', '#1D2671'], // Red to Dark Blue
    ['#4568DC', '#B06AB3'], // Deep Purple to Pink (Medium)
    ['#1A2980', '#26D0CE'], // Deep Blue to Aqua
    ['#e65c00', '#F9D423'], // Deep Orange (Medium)
    ['#DD5E89', '#F7BB97'], // Dark Pink (Medium)
    ['#3ca55c', '#b5ac49'], // Dark Green
    ['#fc4a1a', '#f7b733'], // Bright Orange (Text readable with shadow)
    ['#cc2b5e', '#753a88'], // Purple Love
];

const FlashcardsScreen = ({ navigation, route }) => {
    const themeContext = useTheme();
    const theme = themeContext?.theme || { primary: '#4f46e5', text: '#000', textSecondary: '#666' };
    const isDarkMode = themeContext?.isDarkMode || false;
    const { chapterId, chapterName, flashcardsData, setLabel, setIndex, contentLang: initialContentLang } = route.params || {}; // Get setIndex
    const [contentLang, setContentLang] = useState(initialContentLang || 'en');

    const [loading, setLoading] = useState(true);
    const [cards, setCards] = useState([]);
    const [shuffledGradients, setShuffledGradients] = useState(CARD_GRADIENTS); // Store shuffled gradients
    const [currentIndex, setCurrentIndex] = useState(0);
    const isFlippedRef = useRef(false); // Ref to track flip state without triggering heavy React renders during animation
    const [error, setError] = useState(null);
    const flipSoundRef = useRef(null);

    // Preload Flip Sound
    useEffect(() => {
        const loadSound = async () => {
            try {
                const { sound } = await Audio.Sound.createAsync(
                    require('../../assets/sounds/flip.mp3')
                );
                flipSoundRef.current = sound;
            } catch (e) {
                console.log('Error preloading flip sound:', e);
            }
        };
        loadSound();

        return () => {
            if (flipSoundRef.current) {
                flipSoundRef.current.unloadAsync();
            }
        };
    }, []);

    // Timer State
    const { activeTask } = route.params || {};
    const [taskTimer, setTaskTimer] = useState(0);
    const [isTaskActive, setIsTaskActive] = useState(false);

    useEffect(() => {
        if (activeTask && !isTaskActive) {
            setTaskTimer(activeTask.duration_minutes * 60);
            setIsTaskActive(true);
        }
    }, [activeTask]);

    // Timer logic is now moved to the StudyTimer component

    const finishTask = async () => {
        setIsTaskActive(false);
        try {
            // Get User ID
            const userDataStr = await AsyncStorage.getItem('user_data');
            const userData = userDataStr ? JSON.parse(userDataStr) : null;
            const userId = userData?.user_id || userData?.id;

            if (userId && activeTask) {
                await axios.post(`${API_URL}/update_task_status.php`, {
                    user_id: userId,
                    task_id: activeTask.task_id,
                    status: 'completed'
                });
                Alert.alert("Mission Complete! 🎉", `Great job! You earned ${activeTask.xp_reward} XP!`);
            }
        } catch (e) {
            console.error('[Flashcards] Error finishing task:', e);
        }
    };


    // Handle Hardware Back Button
    useEffect(() => {
        const backAction = () => {
            if (isTaskActive) {
                Alert.alert(
                    "Abandon Mission?",
                    "Flashcard study timer is still running. Do you want to leave?",
                    [
                        { text: "Stay", style: "cancel" },
                        { text: "Leave", style: "destructive", onPress: () => navigation.goBack() }
                    ]
                );
                return true;
            }
            navigation.goBack();
            return true;
        };

        const backHandler = BackHandler.addEventListener(
            "hardwareBackPress",
            backAction
        );

        return () => backHandler.remove();
    }, [isTaskActive, navigation]);




    // Animation Values
    // Standard Flip Animation
    const flipAnim = useRef(new Animated.Value(0)).current;

    useEffect(() => {
        // Shuffle colors once on mount
        setShuffledGradients([...CARD_GRADIENTS].sort(() => Math.random() - 0.5));

        if (chapterId) {
            loadCards();
        } else if (flashcardsData && flashcardsData.length > 0) {
            setCards(flashcardsData);
            setLoading(false);
        } else {
            console.warn("No ChapterId provided to FlashcardsScreen");
            setLoading(false);
            setError("No Chapter Selected");
        }
    }, [chapterId, flashcardsData, contentLang]);

    const loadCards = async (forceRefresh = false) => {
        if (!forceRefresh) {
            // 1. Try cache first (language-scoped)
            const cacheKey = `flashcards_${chapterId}_${contentLang}`;
            try {
                const cachedData = await AsyncStorage.getItem(`@cache_${cacheKey}`);
                if (cachedData) {
                    const parsed = JSON.parse(cachedData);
                    // 24 hour session check
                    if (Date.now() - parsed.timestamp < 24 * 60 * 60 * 1000) {
                        const data = Array.isArray(parsed.data) ? parsed.data : (parsed.data?.data || []);
                        if (data.length > 0) {
                            setCards(data);
                            setLoading(false); // Stop loading immediately if cache found
                            // Continue to fetch fresh data in background if needed
                        }
                    }
                }
            } catch (e) {
                console.log('[Flashcards] Cache error:', e);
            }
        }

        if (!cards || cards.length === 0) setLoading(true);
        setError(null);
        try {
            const response = await fetchFlashcards(chapterId, forceRefresh, contentLang);

            if (response && (response.status === 'success' || Array.isArray(response))) {
                const data = Array.isArray(response) ? response : (response.data || []);
                setCards(data);
            } else {
                // Only set error if we don't have ANY cards (even from cache)
                if (!cards || cards.length === 0) {
                    setError(response?.message || "Failed to load cards");
                }
            }
        } catch (error) {
            console.error("Error loading cards:", error);
            if (!cards || cards.length === 0) {
                setError("Network Error: " + error.message);
            }
        } finally {
            setLoading(false);
        }
    };



    const playFlipSound = async () => {
        try {
            if (flipSoundRef.current) {
                await flipSoundRef.current.replayAsync();
            }
        } catch (error) {
            console.log('Error playing flip sound:', error);
        }
    };

    const flipCard = () => {
        // Play sound asynchronously without blocking the UI thread
        setTimeout(() => playFlipSound(), 0);

        // Use ref to check current state
        if (isFlippedRef.current) {
            Animated.spring(flipAnim, {
                toValue: 0,
                friction: 8, // Higher friction = less overshoot
                tension: 60, // Higher tension = faster
                useNativeDriver: Platform.OS !== 'web',
            }).start();
        } else {
            Animated.spring(flipAnim, {
                toValue: 180,
                friction: 8,
                tension: 60,
                useNativeDriver: Platform.OS !== 'web',
            }).start();
        }
        // Direct ref update completely bypasses React's rendering pipeline on flip!
        isFlippedRef.current = !isFlippedRef.current;
    };

    const nextCard = () => {
        if (currentIndex < cards.length - 1) {
            if (isFlippedRef.current) {
                resetFlip();
                // Wait for flip-back animation to finish before updating index
                setTimeout(() => setCurrentIndex(prev => prev + 1), 250);
            } else {
                // Instant update if the card is already facing front!
                setCurrentIndex(prev => prev + 1);
            }
        }
    };

    const prevCard = () => {
        if (currentIndex > 0) {
            if (isFlippedRef.current) {
                resetFlip();
                // Wait for flip-back animation to finish before updating index
                setTimeout(() => setCurrentIndex(prev => prev - 1), 250);
            } else {
                // Instant update if the card is already facing front!
                setCurrentIndex(prev => prev - 1);
            }
        }
    };

    const resetFlip = () => {
        if (isFlippedRef.current) {
            Animated.timing(flipAnim, {
                toValue: 0,
                duration: 250,
                useNativeDriver: Platform.OS !== 'web',
            }).start();
            isFlippedRef.current = false;
        }
    };

    const shuffleCards = () => {
        resetFlip();
        setTimeout(() => {
            const shuffled = [...cards].sort(() => Math.random() - 0.5);
            setCards(shuffled);
            setCurrentIndex(0);
        }, 300);
    };



    const frontInterpolate = flipAnim.interpolate({
        inputRange: [0, 180],
        outputRange: ['0deg', '180deg'],
    });

    const backInterpolate = flipAnim.interpolate({
        inputRange: [0, 180],
        outputRange: ['180deg', '360deg'],
    });

    const frontOpacity = flipAnim.interpolate({
        inputRange: [89, 90],
        outputRange: [1, 0]
    });

    const backOpacity = flipAnim.interpolate({
        inputRange: [89, 90],
        outputRange: [0, 1]
    });

    const frontAnimatedStyle = {
        transform: [
            { perspective: 1000 },
            { rotateY: frontInterpolate }
        ],
        opacity: frontOpacity
    };

    const backAnimatedStyle = {
        transform: [
            { perspective: 1000 },
            { rotateY: backInterpolate }
        ],
        opacity: backOpacity
    };

    // Get gradient colors for current card
    const getCardGradient = (index) => {
        return shuffledGradients[index % shuffledGradients.length];
    };

    if (loading) return <View style={styles.center}><ActivityIndicator size="large" color={theme.primary} /></View>;

    if (error) return (
        <View style={styles.center}>
            <Text style={{ color: 'red', marginBottom: 10 }}>{error}</Text>
            <TouchableOpacity onPress={loadCards} style={styles.retryBtn}>
                <Text style={{ color: 'white' }}>Retry</Text>
            </TouchableOpacity>
        </View>
    );

    if (!cards || cards.length === 0) return (
        <View style={styles.center}>
            <Ionicons name="albums-outline" size={64} color="#ccc" />
            <Text style={{ color: theme.textSecondary, marginTop: 20 }}>No Flashcards Available for this Chapter.</Text>
            <TouchableOpacity onPress={() => navigation.goBack()} style={[styles.retryBtn, { backgroundColor: theme.textSecondary, marginTop: 20 }]}>
                <Text style={{ color: 'white' }}>Go Back</Text>
            </TouchableOpacity>
        </View>
    );

    const currentCard = cards[currentIndex];

    // Safety check: if card is undefined, show loading or error
    if (!currentCard) {
        return (
            <View style={styles.center}>
                <ActivityIndicator size="large" color={theme.primary} />
            </View>
        );
    }

    const currentGradient = getCardGradient(currentIndex);

    const handleFinish = async () => {
        // console.log("[Flashcards] Finish button clicked");
        // Alert.alert("Debug", "Finish Triggered");

        try {
            // Fix: Retrieve user_data object instead of user_id string
            const userDataStr = await AsyncStorage.getItem('user_data');
            const userData = userDataStr ? JSON.parse(userDataStr) : null;
            const userId = userData?.user_id || userData?.id;

            // console.log(`[Flashcards] User: ${userId}, Chapter: ${chapterId}, Set: ${setIndex}`);

            if (userId && chapterId && setIndex !== undefined) {
                // Alert.alert("Debug", `Saving... User:${userId}`);
                const result = await markSetCompleted(userId, chapterId, setIndex, 'flashcard', 0, cards.length);
                // console.log("[Flashcards] Save Result:", result);
                if (result.status === 'success') {
                    // Alert.alert("Success", "Progress Saved!");
                } else {
                    Alert.alert("Notice", "Progress recorded (local)");
                }
            } else {
                console.warn("[Flashcards] Missing data for save");
                // Alert.alert("Debug", "Missing userId or chapterId");
            }
        } catch (e) {
            console.error("[Flashcards] Finish Loop Error:", e);
            Alert.alert("Error", "Something went wrong finishing");
        } finally {
            // Ensure we ALWAYS go back
            navigation.goBack();
        }
    };



    return (
        <SafeAreaView style={[styles.container, { backgroundColor: isDarkMode ? '#0f172a' : '#f8fafc' }]}>
            <StatusBar barStyle={isDarkMode ? 'light-content' : 'dark-content'} backgroundColor={isDarkMode ? '#0f172a' : '#f8fafc'} />

            {/* Header */}
            <View style={styles.header}>
                <TouchableOpacity onPress={() => navigation.goBack()} style={styles.iconBtn}>
                    <Ionicons name="arrow-back" size={24} color={theme.text} />
                </TouchableOpacity>
                <Text style={[styles.headerTitle, { color: theme.text }]}>
                    {setLabel ? `${setLabel}` : (chapterName || 'Flashcards')}
                </Text>
                <View style={{ flexDirection: 'row', gap: 8, alignItems: 'center' }}>
                    <TouchableOpacity
                        onPress={() => setContentLang(prev => prev === 'mr' ? 'en' : 'mr')}
                        style={{
                            flexDirection: 'row',
                            alignItems: 'center',
                            backgroundColor: isDarkMode ? '#1e293b' : '#ede9fe',
                            paddingHorizontal: 10,
                            paddingVertical: 5,
                            borderRadius: 16,
                            borderWidth: 1,
                            borderColor: contentLang === 'mr' ? '#7c3aed' : (isDarkMode ? '#334155' : '#c4b5fd'),
                        }}
                    >
                        <Text style={{ fontSize: 12, fontWeight: '700', color: contentLang === 'en' ? '#7c3aed' : theme.textSecondary }}>EN</Text>
                        <Text style={{ fontSize: 12, color: theme.textSecondary, marginHorizontal: 4 }}>|</Text>
                        <Text style={{ fontSize: 12, fontWeight: '700', color: contentLang === 'mr' ? '#7c3aed' : theme.textSecondary }}>मराठी</Text>
                    </TouchableOpacity>

                    <StudyTimer initialSeconds={taskTimer} isActive={isTaskActive} onFinish={finishTask} />

                    <TouchableOpacity onPress={shuffleCards} style={styles.iconBtn}>
                        <Ionicons name="shuffle" size={24} color={theme.primary} />
                    </TouchableOpacity>
                </View>
            </View>

            {/* Progress Bar */}
            <View style={styles.progressContainer}>
                <Text style={{ color: theme.textSecondary, marginBottom: 5 }}>
                    Card {currentIndex + 1} of {cards.length}
                </Text>
                <View style={styles.progressBarBg}>
                    <View style={[styles.progressBarFill, {
                        width: `${((currentIndex + 1) / cards.length) * 100}%`,
                        backgroundColor: currentGradient[0]
                    }]} />
                </View>
            </View>



            {/* Card Area */}
            <View style={styles.cardArea}>
                <Pressable
                    onPress={flipCard}
                    style={styles.cardContainer}
                >
                    {/* Front Side */}
                    <Animated.View style={[styles.card, frontAnimatedStyle, { backfaceVisibility: 'hidden' }]}>
                        <LinearGradient
                            colors={currentGradient}
                            start={{ x: 0, y: 0 }}
                            end={{ x: 1, y: 1 }}
                            style={styles.gradientCard}
                        >
                            {/* Glossy Overlay */}
                            <LinearGradient
                                colors={['rgba(255,255,255,0.4)', 'rgba(255,255,255,0)']}
                                style={styles.glossyOverlay}
                            />

                            <Text style={styles.label}>{currentCard.subject || 'Q'} • {currentCard.topic || 'General'}</Text>
                            <View style={styles.centerContent}>
                                <Text style={styles.cardText}>{currentCard.question_front || ''}</Text>
                                <View style={styles.tapHintBadge}>
                                    <Ionicons name="repeat" size={14} color="rgba(255,255,255,0.8)" />
                                    <Text style={styles.tapHint}>Tap to flip</Text>
                                </View>
                            </View>
                        </LinearGradient>
                    </Animated.View>

                    {/* Back Side */}
                    <Animated.View style={[styles.card, styles.cardBack, backAnimatedStyle, { backfaceVisibility: 'hidden' }]}>
                        <LinearGradient
                            colors={[currentGradient[1], currentGradient[0]]} // Reverse gradient for back
                            start={{ x: 0, y: 0 }}
                            end={{ x: 1, y: 1 }}
                            style={styles.gradientCard}
                        >
                            {/* Glossy Overlay */}
                            <LinearGradient
                                colors={['rgba(255,255,255,0.3)', 'rgba(255,255,255,0)']}
                                style={styles.glossyOverlay}
                            />

                            <Text style={styles.label}>ANSWER</Text>
                            <View style={styles.centerContent}>
                                <Text style={[styles.cardText, { fontWeight: 'bold' }]}>{currentCard.answer_back || ''}</Text>
                                <View style={styles.tapHintBadge}>
                                    <Ionicons name="repeat" size={14} color="rgba(255,255,255,0.8)" />
                                    <Text style={styles.tapHint}>Tap to flip</Text>
                                </View>
                            </View>
                        </LinearGradient>
                    </Animated.View>
                </Pressable>
            </View>

            {/* Controls */}
            <View style={styles.controls}>
                <TouchableOpacity
                    style={[styles.btn, {
                        backgroundColor: currentIndex === 0 ? '#ccc' : currentGradient[0],
                        opacity: currentIndex === 0 ? 0.5 : 1
                    }]}
                    onPress={prevCard}
                    disabled={currentIndex === 0}
                >
                    <Ionicons name="arrow-back" size={24} color="white" />
                    <Text style={styles.btnText}>Prev</Text>
                </TouchableOpacity>

                <TouchableOpacity
                    style={[styles.btn, {
                        backgroundColor: currentIndex === cards.length - 1 ? '#22c55e' : (currentIndex === cards.length - 1 ? '#ccc' : currentGradient[1]),
                        opacity: 1
                    }]}
                    onPress={() => {
                        if (currentIndex < cards.length - 1) {
                            nextCard();
                        } else {
                            handleFinish();
                        }
                    }}
                >
                    <Text style={styles.btnText}>{currentIndex === cards.length - 1 ? 'Finish' : 'Next'}</Text>
                    <Ionicons name={currentIndex === cards.length - 1 ? "checkmark-circle" : "arrow-forward"} size={24} color="white" />
                </TouchableOpacity>
            </View>
        </SafeAreaView>
    );
};

const styles = StyleSheet.create({
    container: {
        flex: 1,
        paddingTop: Platform.OS === 'android' ? StatusBar.currentHeight : 0
    },
    center: { flex: 1, justifyContent: 'center', alignItems: 'center' },
    header: { flexDirection: 'row', justifyContent: 'space-between', alignItems: 'center', paddingHorizontal: 20, paddingVertical: 10 },
    headerTitle: { fontSize: 20, fontWeight: 'bold' },
    iconBtn: { padding: 10 },

    progressContainer: { paddingHorizontal: 20, marginBottom: 10 },
    progressBarBg: { height: 6, backgroundColor: '#e2e8f0', borderRadius: 3, overflow: 'hidden' },
    progressBarFill: { height: '100%', borderRadius: 3 },

    swipeHintContainer: {
        flexDirection: 'row',
        justifyContent: 'space-between',
        paddingHorizontal: 20,
        marginBottom: 10,
    },
    swipeHint: {
        flexDirection: 'row',
        alignItems: 'center',
        gap: 4,
        display: 'none'
    },
    swipeHintText: {
        fontSize: 11,
        opacity: 0.6,
    },

    cardArea: { flex: 1, alignItems: 'center', justifyContent: 'center', padding: 20 },
    cardContainer: { width: '100%', maxWidth: 400, height: '100%', maxHeight: 600, flexShrink: 1 },
    card: {
        width: '100%',
        height: '100%',
        borderRadius: 20,
        shadowColor: "#000",
        shadowOffset: { width: 0, height: 8 },
        shadowOpacity: 0.3,
        shadowRadius: 15,
        elevation: 10,
        position: 'absolute',
        top: 0,
    },
    cardBack: {},
    gradientCard: {
        width: '100%',
        height: '100%',
        borderRadius: 20,
        padding: 30,
        justifyContent: 'space-between',
        alignItems: 'center',
    },
    centerContent: { flex: 1, justifyContent: 'center', alignItems: 'center', width: '100%' },
    label: {
        alignSelf: 'flex-start',
        fontSize: 12,
        fontWeight: 'bold',
        letterSpacing: 1,
        color: 'rgba(255, 255, 255, 0.8)',
    },
    cardText: {
        fontSize: 26,
        textAlign: 'center',
        lineHeight: 36,
        fontFamily: 'NotoSans-Bold',
        color: '#FFFFFF',
        // Strong shadow
        textShadowColor: 'rgba(0, 0, 0, 0.2)',
        textShadowOffset: { width: 0, height: 1 },
        textShadowRadius: 3,
    },
    tapHintBadge: {
        flexDirection: 'row',
        alignItems: 'center',
        gap: 6,
        marginTop: 20,
        backgroundColor: 'rgba(255, 255, 255, 0.15)',
        paddingHorizontal: 15,
        paddingVertical: 6,
        borderRadius: 20,
    },
    tapHint: {
        fontSize: 12,
        fontWeight: '700',
        color: 'rgba(255, 255, 255, 0.9)',
        fontFamily: 'NotoSans-Bold',
    },
    glossyOverlay: {
        position: 'absolute',
        top: 0,
        left: 0,
        right: 0,
        height: '50%',
        borderRadius: 20,
    },

    controls: { flexDirection: 'row', justifyContent: 'space-between', padding: 30, paddingBottom: 75 },
    btn: {
        flexDirection: 'row',
        alignItems: 'center',
        paddingVertical: 12,
        paddingHorizontal: 25,
        borderRadius: 30,
        gap: 5,
        shadowColor: "#000",
        shadowOffset: { width: 0, height: 2 },
        shadowOpacity: 0.2,
        shadowRadius: 4,
        elevation: 3,
    },
    btnText: { color: 'white', fontWeight: 'bold', fontSize: 16 },
    retryBtn: { padding: 10, backgroundColor: '#4f46e5', borderRadius: 8 },
    timerContainer: {
        flexDirection: 'row',
        alignItems: 'center',
        backgroundColor: '#e0e7ff',
        paddingHorizontal: 8,
        paddingVertical: 4,
        borderRadius: 20,
        marginRight: 8,
    },
    timerText: {
        color: '#4f46e5',
        fontWeight: 'bold',
        marginRight: 6,
        fontVariant: ['tabular-nums']
    },
});

export default FlashcardsScreen;